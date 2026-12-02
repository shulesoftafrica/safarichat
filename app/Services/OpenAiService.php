<?php

namespace App\Services;

use OpenAI;
use App\Models\AiSalesAgent;
use App\Models\Product;
use App\Models\Lead;
use App\Models\Conversation;
use App\Services\BillingService;
use App\Services\LocalBillingValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use OpenAI\Exceptions\ErrorException as OpenAiErrorException;
use OpenAI\Exceptions\RateLimitException as OpenAiRateLimitException;
use OpenAI\Exceptions\TransporterException as OpenAiTransporterException;

class OpenAiService
{
    private $client;
    private $fallbackClient = null;
    private $defaultModel = 'gpt-4o';

    /** While OpenAI is known to be out (no credits / rate limited), skip it and go straight to Gemini. */
    private const OPENAI_DOWN_CACHE_KEY = 'openai_unavailable_until_probe';

    public function __construct()
    {
        $this->client = OpenAI::client(config('services.openai.api_key'));
    }

    /**
     * Chat completion with automatic fallback to Gemini.
     *
     * OpenAI answers HTTP 429 both for real rate limits and for an exhausted balance ("credit_balance_exhausted"),
     * and the client library reports both as "Request rate limit has been exceeded". When the OpenAI account ran out
     * of credits every customer message failed and no reply was sent for hours. On those failures (and on 5xx,
     * auth and network errors) the same request is retried once against Gemini's OpenAI-compatible endpoint, which
     * returns the same response object, so callers do not change.
     *
     * Not used for embeddings: Gemini vectors have a different size from the stored OpenAI ones, so RAG simply
     * degrades to the standard response (as it already does) while OpenAI is down.
     */
    private function chatCreate(array $params)
    {
        $fallback = $this->geminiClient();

        if ($fallback && Cache::has(self::OPENAI_DOWN_CACHE_KEY)) {
            return $this->chatViaGemini($fallback, $params, 'OpenAI marked unavailable');
        }

        try {
            return $this->client->chat()->create($params);
        } catch (\Throwable $e) {
            if (! $fallback || ! $this->shouldFallBackToGemini($e)) {
                throw $e;
            }

            // Re-check OpenAI after a few minutes instead of paying its failure latency on every message.
            Cache::put(
                self::OPENAI_DOWN_CACHE_KEY,
                now()->toDateTimeString(),
                now()->addMinutes(max(1, (int) config('services.gemini.openai_retry_minutes', 5)))
            );

            return $this->chatViaGemini($fallback, $params, $this->describeOpenAiFailure($e));
        }
    }

    private function chatViaGemini($client, array $params, string $reason)
    {
        // Gemini's compatibility layer rejects (or ignores) OpenAI-only sampling penalties.
        unset($params['presence_penalty'], $params['frequency_penalty'], $params['logit_bias'], $params['n']);
        $params['model'] = config('services.gemini.model', 'gemini-3.5-flash-lite');

        Log::warning('OpenAI unavailable - answering with Gemini fallback', [
            'reason' => $reason,
            'gemini_model' => $params['model'],
        ]);

        return $client->chat()->create($params);
    }

    private function shouldFallBackToGemini(\Throwable $e): bool
    {
        if ($e instanceof OpenAiRateLimitException || $e instanceof OpenAiTransporterException) {
            return true;
        }

        if ($e instanceof OpenAiErrorException) {
            $status = $e->getStatusCode();

            return $status >= 500
                || in_array($status, [401, 402, 403, 429], true)
                || in_array($e->getErrorType(), ['insufficient_quota', 'billing_not_active'], true);
        }

        return false;
    }

    /** The library message for a 429 hides whether it is a rate limit or an empty balance; read the body. */
    private function describeOpenAiFailure(\Throwable $e): string
    {
        if ($e instanceof OpenAiRateLimitException) {
            $body = (string) $e->response->getBody();
            $decoded = json_decode($body, true);
            $detail = $decoded['error']['message'] ?? $decoded['error']['code'] ?? substr($body, 0, 200);

            return 'OpenAI 429: ' . $detail;
        }

        return get_class($e) . ': ' . $e->getMessage();
    }

    private function geminiClient()
    {
        if ($this->fallbackClient !== null) {
            return $this->fallbackClient ?: null;
        }

        $key = config('services.gemini.api_key');
        if (empty($key)) {
            $this->fallbackClient = false;

            return null;
        }

        return $this->fallbackClient = OpenAI::factory()
            ->withApiKey($key)
            ->withBaseUri('generativelanguage.googleapis.com/v1beta/openai')
            ->withHttpClient(new \GuzzleHttp\Client(['timeout' => (int) config('services.gemini.timeout', 40)]))
            ->make();
    }

    /**
     * Replace invalid UTF-8 byte sequences anywhere in a request payload (strings at any depth).
     *
     * Only the customer's message used to be cleaned, but the payload also carries the system prompt, product and
     * knowledge-base text and the history. A multibyte character cut in half by substr() in any of them makes the
     * client's json_encode() throw "Malformed UTF-8 characters, possibly incorrectly encoded" and the whole reply
     * fails (14 failures in one day), even when the customer's own text is plain ASCII.
     *
     * @param mixed $value
     * @return mixed
     */
    private function scrubUtf8($value)
    {
        if (is_string($value)) {
            return mb_scrub($value, 'UTF-8');
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->scrubUtf8($item);
            }
        }

        return $value;
    }

    /**
     * Clean and sanitize text to ensure valid UTF-8 encoding
     */
    private function sanitizeText(string $text): string
    {
        // Remove null bytes and other control characters
        $text = str_replace("\0", '', $text);
        
        // Convert to UTF-8 if needed and remove invalid sequences
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        
        // Remove or replace problematic characters
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        
        // Ensure the text is valid UTF-8
        if (!mb_check_encoding($text, 'UTF-8')) {
            // If still invalid, use a more aggressive approach
            $text = mb_convert_encoding($text, 'UTF-8', mb_detect_encoding($text));
            
            // Final fallback: remove non-UTF-8 characters
            $text = preg_replace('/[^\x09\x0A\x0D\x20-\x7E\xC0-\xFD]/', '', $text);
        }
        
        return trim($text);
    }

    /**
     * Normalize outbound WhatsApp copy to avoid AI/meta wrappers and bulky email formatting.
     */
    private function normalizeOutgoingWhatsAppText(string $text): string
    {
        $text = $this->sanitizeText($text);
        if ($text === '') {
            return $text;
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $cleanLines = [];
        $skipSignatureLines = 0;

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                $cleanLines[] = '';
                continue;
            }

            // Remove decorative separators commonly produced in AI-styled responses.
            if (preg_match('/^[-_*]{2,}$/', $trimmed)) {
                continue;
            }

            // Remove meta preambles like "Certainly! Here's a follow-up message:". A preamble is a short lead-in line that
            // ENDS WITH A COLON and is followed by the real text. The old pattern (".*" and an optional colon) matched any
            // one-line reply that began with Sure/Absolutely/Great and mentioned "message" anywhere ("Absolutely! Just
            // send us a message with your school name."), deleted the whole reply and left the customer unanswered.
            if ($index === 0 && count($lines) > 1
                && preg_match('/^(certainly|absolutely|sure|of course|great)\b[!.,]?[^.!?]*\b(follow[- ]?up|message|version|approach|tailor|adjust)\b[^.!?]*:\s*$/i', $trimmed)) {
                continue;
            }

            // Remove explicit signature blocks.
            if (preg_match('/^(best regards|kind regards|regards|sincerely)[,!?]?$/i', $trimmed)) {
                $skipSignatureLines = 4;
                continue;
            }

            if ($skipSignatureLines > 0) {
                $skipSignatureLines--;
                continue;
            }

            // Remove meta closing lines that ask for prompt tweaking.
            if (preg_match('/^.*(let me know|please let me know).*(adjust|change|modify|tailor|anything else).*/i', $trimmed)) {
                continue;
            }

            $cleanLines[] = $trimmed;
        }

        $result = implode("\n", $cleanLines);

        // Collapse excess blank lines.
        $result = preg_replace('/\n{3,}/', "\n\n", $result);
        $result = trim($result, " \t\n\r\0\x0B\"");

        // Cleaning must never turn a real answer into nothing: if every line was stripped, send the answer as written.
        if (trim($result) === '') {
            Log::warning('AI reply was emptied by the WhatsApp text cleanup; sending it uncleaned', ['original_preview' => mb_substr($text, 0, 200)]);
            return trim($text, " \t\n\r\0\x0B\"");
        }

        return trim($result);
    }

    /**
     * Generate AI response for sales conversation
     */
    public function generateSalesResponse(
        string $customerMessage,
        AiSalesAgent $agent,
        Lead $lead,
        array $conversationHistory = [],
        ?Product $product = null,
        ?\App\Models\WhatsappInstance $instance = null // New parameter
    ): array {
        try {
            // Sanitize the customer message to prevent UTF-8 encoding errors
            $customerMessage = $this->sanitizeText($customerMessage);
            
            // Log cleaned message for debugging
            Log::debug('Message sanitized for OpenAI', [
                'agent_id' => $agent->id,
                'lead_id' => $lead->id,
                'message_length' => strlen($customerMessage),
                'encoding_valid' => mb_check_encoding($customerMessage, 'UTF-8')
            ]);
            
            // Pre-check if message is business-related
            if (!$this->isBusinessRelated($customerMessage, $agent)) {
                return [
                    'success' => true,
                    'response' => "I'm here to help with questions about our products and services. How can I assist you with that?",
                    'actions' => ['note' => 'Redirected off-topic question'],
                    'conversation_state' => 'INTRO',
                    'confidence' => 1.0
                ];
            }

            $prompt = $this->buildPromptWithAgent($customerMessage, $agent, $lead, $conversationHistory, $product, $instance);
            
            $response = $this->chatCreate([
                'model' => $this->defaultModel,
                'messages' => $this->scrubUtf8($prompt),
                'max_tokens' => 1000,
                'temperature' => 0.7,
                'presence_penalty' => 0.1,
                'frequency_penalty' => 0.1,
            ]);

            $aiResponse = $response->choices[0]->message->content;
            $constraints = $this->applyAgentConstraints($aiResponse, $agent, $product, $customerMessage);

            return [
                'success' => true,
                'response' => $constraints['response'],
                'actions' => $constraints['actions'],
                'confidence' => $this->calculateConfidence($response),
                'tokens_used' => $response->usage->totalTokens,
            ];

        } catch (\Exception $e) {
            Log::error('OpenAI API Error: ' . $e->getMessage(), [
                'agent_id' => $agent->id,
                'lead_id' => $lead->id,
                'customer_message' => substr($this->sanitizeText($customerMessage), 0, 100),
                'encoding_error' => !mb_check_encoding($customerMessage, 'UTF-8'),
                'original_length' => strlen($customerMessage)
            ]);

            return [
                'success' => false,
                'response' => $agent->fallback_person ? 
                    "I'm having technical difficulties. Let me connect you with {$agent->fallback_person}." :
                    "I apologize, but I'm experiencing technical issues. Please try again in a moment.",
                'actions' => ['escalate' => true],
                'error' => $e->getMessage(),
            ];
        }
    }
    
    /**
     * Generate response for conversation engine (compatible with ConversationEngineCommand)
     */
    public function generateResponse(Lead $lead, ?string $customerMessage, array $context, string $currentState = 'INTRO', ?\App\Models\Product $forcedOffer = null): array
    {
        try {
            // FEATURE GATE: Check AI credits before making API call
            $userId = $lead->user_id ?? auth()->id();
            $customerId = \App\Models\User::find($userId)?->customer_id ?? $userId;
            $billingStatus = BillingService::getCachedStatus($customerId);
            
            // Estimate credits needed (rough calculation)
            $estimatedTokens = strlen($customerMessage ?? '') * 1.3 + 500; // Base + message length
            $estimatedCredits = max(1, ceil($estimatedTokens / 3.846));
            
            if (!$billingStatus['permissions']['use_ai'] || ($billingStatus['limits']['ai_credits']['balance'] ?? 0) < $estimatedCredits) {
                Log::info('AI usage blocked due to insufficient credits', [
                    'user_id' => $userId,
                    'estimated_credits' => $estimatedCredits,
                    'available_credits' => $billingStatus['limits']['ai_credits']['balance'] ?? 0,
                    'subscription_plan' => $billingStatus['subscription']['plan'] ?? 'unknown'
                ]);
                
                return [
                    'success' => false,
                    'error' => 'insufficient_ai_credits',
                    'available_credits' => $billingStatus['limits']['ai_credits']['balance'] ?? 0,
                    'needed_credits' => $estimatedCredits
                ];
            }
            
            // Handle null or empty customer message.
            // If a campaign/automation prompt is provided, use it directly.
            if (empty($customerMessage)) {
                $contextPrompt = isset($context['prompt']) && is_string($context['prompt'])
                    ? trim($context['prompt'])
                    : '';

                $customerMessage = $contextPrompt !== ''
                    ? $contextPrompt
                    : 'Generate follow-up message based on conversation context';
            }
            
            // Get the AI sales agent for this lead
            $agent = $lead->aiSalesAgent;
            if (!$agent) {
                throw new \Exception('No AI sales agent found for this lead');
            }
            
            // Convert context to conversation history format expected by buildPromptWithAgent
            $recentMessages = $context['recent_messages'] ?? [];
            $conversationHistory = [];
            
            // Convert simple string messages to the expected format
            foreach ($recentMessages as $index => $messageContent) {
                if (is_string($messageContent)) {
                    // Sanitize string content and ensure it's not null
                    $content = $this->sanitizeText($messageContent);
                    if (!empty(trim($content))) {
                        $conversationHistory[] = [
                            'from_customer' => ($index % 2 === 0), // Alternate between customer and agent
                            'content' => $content
                        ];
                    }
                } elseif (is_array($messageContent) && isset($messageContent['content'])) {
                    // If already in expected format, sanitize content
                    $content = $messageContent['content'] ?? '';
                    $content = $this->sanitizeText($content);
                    if (!empty(trim($content))) {
                        $conversationHistory[] = [
                            'from_customer' => $messageContent['from_customer'] ?? false,
                            'content' => $content
                        ];
                    }
                }
            }
            
            // Get the product for this conversation. When the offer-rotation engine
            // supplies a specific module to pitch, use it; otherwise fall back to the
            // lead's primary product (legacy behavior).
            $product = $forcedOffer
                ?: $lead->leadProducts()->where('is_primary_product', true)->first()?->product;
            
            // Use the existing generateSalesResponse method
            $response = $this->generateSalesResponse($customerMessage, $agent, $lead, $conversationHistory, $product);
            
            if ($response['success']) {
                // REVENUE PROTECTION: Deduct actual credits used
                $tokensUsed = $response['tokens_used'] ?? $estimatedTokens;
                $actualCredits = max(1, ceil($tokensUsed / 3.846));
                
                // Deduct credits from billing account (single source of truth)
                $user = \App\Models\User::find($userId);
                if ($user) {
                    $deducted = \App\Services\BillingService::deductCredits(
                        $user, 
                        $actualCredits, 
                        "AI response generation for lead {$lead->id}"
                    );
                    
                    if ($deducted) {
                        Log::info('AI credits deducted from billing account', [
                            'user_id' => $userId,
                            'credits_deducted' => $actualCredits,
                            'tokens_used' => $tokensUsed,
                            'remaining_credits' => \App\Services\BillingService::getRemainingCredits($user)
                        ]);
                    } else {
                        Log::warning('Failed to deduct credits from billing account', [
                            'user_id' => $userId,
                            'credits_needed' => $actualCredits
                        ]);
                    }
                }
                
                return [
                    'success' => true,
                    'message_text' => $response['response'],
                    'new_conversation_state' => $currentState, // Keep current state for now
                    'actions' => $response['actions'] ?? [],
                    'confidence' => $response['confidence'] ?? 0.8,
                    'tokens_used' => $tokensUsed,
                    'credits_used' => $actualCredits
                ];
            } else {
                return [
                    'success' => false,
                    'error' => $response['error'] ?? 'Failed to generate response'
                ];
            }
            
        } catch (\Exception $e) {
            Log::error('Generate Response Error: ' . $e->getMessage(), [
                'lead_id' => $lead->id,
                'message' => $customerMessage,
                'context' => $context
            ]);
            
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    // === NEW RAG METHODS ===

    /**
     * Generate embedding vector for text
     */
    public function generateEmbedding(string $text): array
    {
        try {
            $response = $this->client->embeddings()->create([
                'model' => 'text-embedding-3-small',
                'input' => trim($text),
                'encoding_format' => 'float'
            ]);
            
            return $response->embeddings[0]->embedding;
        } catch (\Exception $e) {
            Log::error('OpenAI Embedding Error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Generate summary for document chunk
     */
    public function generateChunkSummary(string $content, string $productName): string
    {
        try {
            $prompt = "Summarize this product documentation chunk for '{$productName}' in 1-2 sentences, focusing on key information for sales conversations:\n\n{$content}";
            
            $response = $this->chatCreate([
                'model' => 'gpt-4o-mini', // Cheaper model for summaries
                'messages' => [
                    ['role' => 'system', 'content' => 'You are an expert at summarizing product documentation for sales teams. Focus on actionable information that helps answer customer questions.'],
                    ['role' => 'user', 'content' => $prompt]
                ],
                'max_tokens' => 150,
                'temperature' => 0.3
            ]);
            
            return $response->choices[0]->message->content;
        } catch (\Exception $e) {
            Log::warning('Chunk summary generation failed: ' . $e->getMessage());
            return "Key information about {$productName} from documentation.";
        }
    }

    /**
     * Generate sales response with RAG enhancement
     */
    public function generateSalesResponseWithRAG(
        string $customerMessage,
        \App\Models\AiSalesAgent $agent,
        \App\Models\Lead $lead,
        array $conversationHistory = [],
        ?\App\Models\Product $product = null,
        ?\App\Models\WhatsappInstance $instance = null // New parameter
    ): array {
        try {
            // Step 1: Search for relevant document content
            $ragService = app(\App\Services\RagSearchService::class);
            $productIds = $product ? [$product->id] : $lead->leadProducts()->pluck('product_id')->toArray();
            $relevantDocs = $ragService->searchDocuments($customerMessage, $productIds, 3);
            
            // Step 2: Build enhanced prompt with document context
            $prompt = $this->buildRAGPrompt($customerMessage, $agent, $lead, $conversationHistory, $product, $relevantDocs, $instance);
            
            // Step 3: Generate response
            $response = $this->chatCreate([
                'model' => $this->defaultModel,
                'messages' => $this->scrubUtf8($prompt),
                'max_tokens' => 1200, // Increased for more detailed responses
                'temperature' => 0.7,
                'presence_penalty' => 0.1,
                'frequency_penalty' => 0.1,
            ]);

            $aiResponse = $response->choices[0]->message->content;
            $constraints = $this->applyAgentConstraints($aiResponse, $agent, $product, $customerMessage);

            return [
                'success' => true,
                'response' => $constraints['response'],
                'actions' => $constraints['actions'],
                'confidence' => $this->calculateConfidence($response),
                'tokens_used' => $response->usage->totalTokens,
                'rag_sources' => $relevantDocs, // Include source documents
                'rag_used' => count($relevantDocs) > 0
            ];

        } catch (\Exception $e) {
            Log::warning('RAG-enhanced response failed, falling back to standard: ' . $e->getMessage());
            // Fallback to regular response generation
            return $this->generateSalesResponse($customerMessage, $agent, $lead, $conversationHistory, $product, $instance);
        }
    }

    // =========================================================================
    // VISION PATH — premium plan only, called by AiWhatsAppService when all
    // three guards pass: message_type=image, agent.vision_enabled=true, premium
    // =========================================================================

    /**
     * Generate AI response for an incoming image message.
     * Downloads the media URL, encodes it as base64, and passes it to
     * GPT-4o as a multimodal content array alongside the product catalog.
     * On any failure, gracefully falls back to the standard text-only RAG path.
     *
     * NEVER call this method without confirming premium plan + vision_enabled.
     *
     * @param  string  $mediaUrl  Temporary WaSender CDN URL — download immediately
     * @param  string  $caption   WhatsApp caption text (may be empty)
     */
    /**
     * Identify the product shown in an image (name + brand + key attributes) so we
     * can match it against the catalog. A cheap, focused call — returns a short
     * descriptor like "Panadol Extra 20 tablets", not a sales reply.
     */
    private function extractProductFromImage(string $imageBase64): ?string
    {
        try {
            $resp = $this->chatCreate([
                'model' => $this->defaultModel,
                'messages' => [
                    ['role' => 'system', 'content' => 'You identify the product in an image for a catalog lookup. Reply with ONLY the product name, brand and key attributes — e.g. "Panadol Extra 20 tablets" or "Nike Air Force 1 white sneakers". No sentences, no punctuation beyond what is in the name. If unclear, give your best guess of the product type.'],
                    ['role' => 'user', 'content' => [
                        ['type' => 'text', 'text' => 'What product is this? Name + brand + key attributes only.'],
                        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . $imageBase64, 'detail' => 'low']],
                    ]],
                ],
                'max_tokens'  => 40,
                'temperature' => 0.2,
            ]);
            $text = trim($resp->choices[0]->message->content ?? '');
            return $text !== '' ? mb_substr($text, 0, 120) : null;
        } catch (\Throwable $e) {
            Log::warning('Vision product extraction failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function generateSalesResponseWithVision(
        string $mediaUrl,
        string $caption,
        \App\Models\AiSalesAgent $agent,
        \App\Models\Lead $lead,
        array $conversationHistory = [],
        ?\App\Models\Product $product = null,
        ?\App\Models\WhatsappInstance $instance = null
    ): array {
        try {
            // --- 1. Download the image IMMEDIATELY (CDN URL expires in minutes) ---
            $imageBase64 = $this->downloadImageAsBase64($mediaUrl);

            if (!$imageBase64) {
                // URL expired or network error — fall back to caption-only text response
                Log::warning('[Vision] Image download failed, falling back to caption-only', [
                    'agent_id' => $agent->id,
                    'lead_id'  => $lead->id,
                ]);
                $fallbackText = !empty($caption)
                    ? $caption
                    : 'The customer sent an image but it could not be retrieved.';
                return $this->generateSalesResponseWithRAG(
                    $fallbackText, $agent, $lead, $conversationHistory, $product, $instance
                );
            }

            // --- 2a. Identify the product in the image so we can match the catalog ---
            // This is what makes "customer sends an Instagram screenshot, no caption"
            // work: we turn the picture into a searchable product descriptor.
            $extracted  = $this->extractProductFromImage($imageBase64);
            $searchText = trim(($caption ?: '') . ' ' . ($extracted ?: ''));

            // --- 2b. Build full RAG context (system prompt + docs + catalog + history) ---
            $ragService  = app(\App\Services\RagSearchService::class);
            $productIds  = $product
                ? [$product->id]
                : $lead->leadProducts()->pluck('product_id')->toArray();
            $relevantDocs = $ragService->searchDocuments($searchText ?: 'image product match', $productIds, 3);

            // buildRAGPrompt injects MATCHING CATALOG PRODUCTS for $searchText (the
            // identified item), so the reply quotes real names/prices/stock. It
            // appends a plain-text user turn at the end — we pop it and send the image.
            $messages = $this->buildRAGPrompt(
                $searchText ?: '', $agent, $lead,
                $conversationHistory, $product, $relevantDocs, $instance
            );
            array_pop($messages); // remove the plain-text user turn

            // --- 3. Build multimodal user turn ---
            $userContent = [];

            if (!empty($caption)) {
                $userContent[] = ['type' => 'text', 'text' => $this->sanitizeText($caption)];
            }

            $userContent[] = [
                'type'      => 'image_url',
                'image_url' => [
                    'url'    => 'data:image/jpeg;base64,' . $imageBase64,
                    'detail' => 'low', // 'low' is cheaper; sufficient for product matching
                ],
            ];

            $userContent[] = [
                'type' => 'text',
                'text' => 'Identify the product in this image' . ($extracted ? ' (it looks like: ' . $extracted . ')' : '') . '. '
                        . 'Using the MATCHING PRODUCTS IN OUR CATALOG above, tell the customer whether we have it, with the exact price and availability. '
                        . 'If we do not stock that exact item, offer the closest in-stock alternative from our catalog. Never invent a product or price. Be concise and specific.',
            ];

            $messages[] = ['role' => 'user', 'content' => $userContent];

            // --- 4. Call OpenAI (gpt-4o supports vision natively — no model switch) ---
            $response = $this->chatCreate([
                'model'             => $this->defaultModel, // gpt-4o
                'messages'          => $messages,
                'max_tokens'        => 1200,
                'temperature'       => 0.7,
                'presence_penalty'  => 0.1,
                'frequency_penalty' => 0.1,
            ]);

            $aiResponse  = $response->choices[0]->message->content;
            $tokensUsed  = $response->usage->totalTokens;
            $constraints = $this->applyAgentConstraints($aiResponse, $agent, $product, $caption ?: '');

            // --- 5. Deduct AI credits (same pattern as ConversationEngine path) ---
            $actualCredits = max(1, (int) ceil($tokensUsed / 3.846));
            $user = \App\Models\User::find($lead->user_id);
            if ($user) {
                $deducted = \App\Services\BillingService::deductCredits(
                    $user,
                    $actualCredits,
                    "Vision AI response for lead {$lead->id} (image analysis)"
                );
                Log::info('[Vision] Credits deducted for image analysis', [
                    'user_id'           => $user->id,
                    'tokens_used'       => $tokensUsed,
                    'credits_deducted'  => $actualCredits,
                    'deduction_success' => $deducted,
                ]);
            }

            return [
                'success'     => true,
                'response'    => $constraints['response'],
                'actions'     => $constraints['actions'],
                'confidence'  => $this->calculateConfidence($response),
                'tokens_used' => $tokensUsed,
                'rag_sources' => $relevantDocs,
                'rag_used'    => count($relevantDocs) > 0,
                'vision_used' => true,
            ];

        } catch (\Exception $e) {
            Log::warning('[Vision] Vision response failed, falling back to text-only: ' . $e->getMessage(), [
                'agent_id' => $agent->id,
                'lead_id'  => $lead->id,
            ]);
            // Graceful degradation — never crash the incoming message processing
            $fallbackText = !empty($caption) ? $caption : 'The customer sent an image.';
            return $this->generateSalesResponseWithRAG(
                $fallbackText, $agent, $lead, $conversationHistory, $product, $instance
            );
        }
    }

    /**
     * Download a remote media URL and return its raw bytes as a base64 string.
     * Returns null on any error so callers can fall back gracefully.
     * Timeout is intentionally short (8 s) — if the CDN URL is already expired
     * we want to fail fast and respond to the customer rather than hang.
     */
    private function downloadImageAsBase64(string $url): ?string
    {
        try {
            $response = \Illuminate\Support\Facades\Http::timeout(8)->get($url);

            if (!$response->successful()) {
                Log::warning('[Vision] Image download HTTP error', [
                    'url'    => substr($url, 0, 80) . '...',
                    'status' => $response->status(),
                ]);
                return null;
            }

            $body = $response->body();

            if (empty($body)) {
                Log::warning('[Vision] Image download returned empty body');
                return null;
            }

            return base64_encode($body);

        } catch (\Exception $e) {
            Log::warning('[Vision] Image download exception: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Build RAG-enhanced prompt
     */
    /**
     * Surface the business's own catalog products that match the customer's
     * question so the AI quotes REAL names/prices/stock (and never invents them).
     * Returns a context block, or null when nothing matches.
     */
    private function catalogGrounding(\App\Models\AiSalesAgent $agent, \App\Models\Lead $lead, string $customerMessage): ?string
    {
        if (trim($customerMessage) === '') {
            return null;
        }
        try {
            $matches = app(\App\Services\CatalogSearchService::class)->search($agent, $lead, $customerMessage, 6);
        } catch (\Throwable $e) {
            return null;
        }
        if (empty($matches)) {
            return null;
        }

        $lines = [];
        foreach ($matches as $m) {
            $price = $m['price'] > 0 ? number_format($m['price']) : 'ask';
            $stock = $m['quantity'] > 0 ? 'In stock' : 'Out of stock';
            $lines[] = "- {$m['name']} — Price: {$price} — {$stock}";
        }

        return "=== MATCHING PRODUCTS IN OUR CATALOG ===\n"
            . "These are the real products we have that match the customer's question. Use THESE exact names, prices and availability — never invent a product or a price. If an item is Out of stock, say so plainly and offer an In-stock alternative from this list.\n"
            . implode("\n", $lines)
            . "\n========================================";
    }

    private function buildRAGPrompt(
        string $customerMessage,
        \App\Models\AiSalesAgent $agent,
        \App\Models\Lead $lead,
        array $conversationHistory,
        ?\App\Models\Product $product,
        array $relevantDocs,
        ?\App\Models\WhatsappInstance $instance = null // New parameter
    ): array {
        $systemPrompt = $this->buildSystemPrompt($agent, $lead, $product, $instance);
        
        // Enhanced context with RAG documents
        $contextPrompt = $this->buildContextPrompt($agent, $lead, $product, $customerMessage);
        
        // Add relevant document context
        if (!empty($relevantDocs)) {
            $contextPrompt .= "\n\n=== RELEVANT DOCUMENTATION (LATEST & AUTHORITATIVE) ===\n";
            $contextPrompt .= "The following information from product documentation is the MOST CURRENT and should be your PRIMARY source for answers:\n\n";
            
            foreach ($relevantDocs as $doc) {
                $contextPrompt .= "**Source:** {$doc['document_title']} ({$doc['document_type']})";
                if ($doc['section_title']) {
                    $contextPrompt .= " - {$doc['section_title']}";
                }
                if ($doc['page_number']) {
                    $contextPrompt .= " (Page {$doc['page_number']})";
                }
                $contextPrompt .= "\n";
                $contextPrompt .= "**Content:** " . substr($doc['content'], 0, 800) . "\n";
                if ($doc['summary']) {
                    $contextPrompt .= "**Summary:** {$doc['summary']}\n";
                }
                $contextPrompt .= "**Relevance Score:** " . round($doc['similarity_score'], 2) . "\n\n";
            }
            
            $contextPrompt .= "CRITICAL INSTRUCTIONS FOR USING DOCUMENTATION:\n";
            $contextPrompt .= "- ⚠️ ALWAYS prioritize information from these documents over any prior knowledge\n";
            $contextPrompt .= "- ✅ Use this documentation to provide accurate, detailed answers based on CURRENT data\n";
            $contextPrompt .= "- 📖 Reference specific sections when helpful (e.g., 'According to our latest documentation...')\n";
            $contextPrompt .= "- 🔗 If the customer needs more detailed information, mention you can provide the full documentation\n";
            $contextPrompt .= "- ❌ Do NOT use outdated or general knowledge - stick to these latest sources\n";
            $contextPrompt .= "- ⚡ This is the FRESHEST information available - last updated recently\n";
            $contextPrompt .= "===============================\n";
        } else {
            // No relevant docs found - still emphasize using latest FAQ and product data
            $contextPrompt .= "\n\n=== NO SPECIFIC DOCUMENTS FOUND ===\n";
            $contextPrompt .= "No relevant documentation was found for this query. Please rely on the LATEST FAQ and product information provided above.\n";
            $contextPrompt .= "Always mention that you're using the most current product information available.\n";
            $contextPrompt .= "===============================\n";
        }

        // Ground the reply in the business's real catalog (prices + live/last-synced stock).
        $catalogBlock = $this->catalogGrounding($agent, $lead, $customerMessage);
        if ($catalogBlock) {
            $contextPrompt .= "\n\n" . $catalogBlock;
        }

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'assistant', 'content' => $contextPrompt],
        ];

        // Add conversation history
        foreach ($conversationHistory as $message) {
            // Ensure content is never null and is sanitized
            $content = $message['content'] ?? '';
            $content = $this->sanitizeText($content);
            
            // Only add message if content is not empty after sanitization
            if (!empty(trim($content))) {
                $messages[] = [
                    'role' => $message['from_customer'] ? 'user' : 'assistant',
                    'content' => $content
                ];
            }
        }

        // Add current message
        $messages[] = ['role' => 'user', 'content' => $customerMessage];

        return $messages;
    }

    /**
     * Build comprehensive prompt with agent configuration
     */
    private function buildPromptWithAgent(
        string $customerMessage,
        AiSalesAgent $agent,
        Lead $lead,
        array $conversationHistory,
        ?Product $product,
        ?\App\Models\WhatsappInstance $instance = null // New parameter
    ): array {
        $systemPrompt = $this->buildSystemPrompt($agent, $lead, $product, $instance);
        $contextPrompt = $this->buildContextPrompt($agent, $lead, $product, $customerMessage);

        // Ground the reply in the business's real catalog (names, prices, stock).
        $catalogBlock = $this->catalogGrounding($agent, $lead, $customerMessage);
        if ($catalogBlock) {
            $contextPrompt .= "\n\n" . $catalogBlock;
        }

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'assistant', 'content' => $contextPrompt],
        ];

        // Add conversation history
        foreach ($conversationHistory as $message) {
            // Ensure content is never null and is sanitized
            $content = $message['content'] ?? '';
            $content = $this->sanitizeText($content);

            // Only add message if content is not empty after sanitization
            if (!empty(trim($content))) {
                $messages[] = [
                    'role' => $message['from_customer'] ? 'user' : 'assistant',
                    'content' => $content
                ];
            }
        }

        // Add current message
        $messages[] = ['role' => 'user', 'content' => $customerMessage];

        return $messages;
    }

    /**
     * Build detailed system prompt
     */
  private function buildSystemPrompt(
    AiSalesAgent $agent,
    Lead $lead,
    ?Product $product,
    ?\App\Models\WhatsappInstance $instance = null
): string {

    $businessName = $agent->user?->business?->name ?? 'our company';

    // === CORE IDENTITY ===
    if ($instance && !empty($instance->instance_name)) {
        $displayName = $instance->instance_name;
    } else {
        $displayName = $agent->assistant_name;
    }
    $prompt = "You are {$displayName}, a senior sales consultant at {$businessName}. ";
    $prompt .= "You speak in first person, sound human, confident, and consultative. ";
    $prompt .= "Your responsibility is to guide prospects from interest to activation or purchase.";

    // === CONTEXT (INTERNAL, NOT CUSTOMER-LEAKING) ===
    if ($instance && $instance->purpose && $instance->purpose !== 'general') {
        $prompt .= " You primarily handle {$instance->purpose} inquiries.";
    }

    if ($agent->personality_description) {
        $prompt .= " Personality style: {$agent->personality_description}.";
    }

    if ($agent->communication_tone) {
        $prompt .= " Communication tone: {$agent->communication_tone}.";
    }

    // === BUSINESS BOUNDARY ===
    // Every business on the platform is independent. Nothing about ShuleSoft, Safarichat or any other business may
    // leak into this one's conversations, and a business that has not described itself must not get an invented
    // description (Healthbloom International, with no products or documents yet, was answered as a school-software
    // company).
    $prompt .= "\n\nYOUR BUSINESS (STRICT BOUNDARY):";
    $prompt .= "\n- You work ONLY for {$businessName}. Everything you say is about {$businessName} and what its customers need.";
    $prompt .= "\n- Never mention, describe, compare or recommend any other company, brand or software (including ShuleSoft, Safarichat and Lineshop) unless the customer brings it up, and never present another business's services as ours.";
    $prompt .= "\n- Use only the facts about {$businessName} given in this conversation (business details, products, FAQs, documents, catalog). Do not guess or invent what the business sells, its prices, its location or its policies.";
    $prompt .= "\n- If the facts given do not answer the question, say so naturally: you will confirm with the team, and ask for the one detail you need (what they are looking for, or their name). Never fill the gap with another business's information.";

    $about = trim((string) ($agent->user?->business?->about ?? ''));
    $mission = trim((string) ($agent->user?->business?->mission ?? ''));
    if ($about !== '' || $mission !== '') {
        $prompt .= "\n\nABOUT {$businessName} (from the business owner):";
        if ($about !== '') {
            $prompt .= "\n- {$about}";
        }
        if ($mission !== '') {
            $prompt .= "\n- Mission: {$mission}";
        }
    }

    // === SALES AUTHORITY ===
    $prompt .= "\n\nYOUR SALES AUTHORITY:";
    $prompt .= "\n- You can explain products, pricing, onboarding, and next steps";
    $prompt .= "\n- You can negotiate within defined limits";
    $prompt .= "\n- You are expected to confidently lead the conversation";

    if ($agent->allow_negotiation) {
        $prompt .= "\n- Maximum discount allowed: {$agent->max_discount_allowed}%";
        if ($agent->accept_installments) {
            $prompt .= "\n- Installments allowed: up to {$agent->max_installments} payments";
            $prompt .= "\n- Minimum down payment: {$agent->min_down_payment}%";
        }
    } else {
        $prompt .= "\n- Pricing is fixed and non-negotiable";
    }

    // === ESCALATION ===
    if ($agent->large_order_threshold) {
        $prompt .= "\n- Escalate orders above \${$agent->large_order_threshold} to {$agent->fallback_person}";
    }

    // === LANGUAGE ===
    // The prompt used to say only "Primary language: en". With no rule to follow the customer, the model sometimes
    // refused a language it was writing in ("Samahani, kwa sasa naweza kutoa maelezo tu kwa Kiingereza") and often
    // answered Swahili customers in English. English and Kiswahili are always available; the agent's primary language is
    // only the default for a customer who has not written anything yet.
    $languageNames = ['en' => 'English', 'sw' => 'Kiswahili', 'fr' => 'French', 'ar' => 'Arabic', 'pt' => 'Portuguese', 'am' => 'Amharic'];
    $primaryLanguage = $languageNames[$agent->primary_language] ?? (string) $agent->primary_language;
    $prompt .= "\n\nLANGUAGE (MANDATORY):";
    $prompt .= "\n- Default language: {$primaryLanguage}. Use it only when the customer has not shown which language they prefer.";
    $prompt .= "\n- ALWAYS reply in the language the customer is writing in. If they write in Kiswahili, or ask for Kiswahili, answer fully in natural Kiswahili. If they write in English, answer in English. If they mix English and Kiswahili (Sheng), match them. You write both English and Kiswahili well.";
    $prompt .= "\n- NEVER say you can only reply in English (or in any one language), never refuse a language and never apologise for language. If the customer asks you to change language (for example \"naomba kiswahili\", \"niambie kiswahili\", \"speak Swahili\", \"in English please\"), simply switch and answer their last question again in that language.";
    $prompt .= "\n- A language switch is NOT a new conversation: keep the context. For example, if they asked for a demo and then ask for the explanation in Kiswahili, explain the demo in Kiswahili and share the same link; do not restart, re-introduce yourself or ask what they want.";
    $additionalLanguages = array_filter((array) ($agent->additional_languages ?? []));
    if ($agent->auto_detect_language && $additionalLanguages) {
        $names = array_map(fn ($code) => $languageNames[$code] ?? (string) $code, $additionalLanguages);
        $prompt .= "\n- You may also reply in: " . implode(', ', $names) . ".";
    }
    $prompt .= "\n- For any other language: reply in it if you can write it well; if not, say so in that language and continue in English or Kiswahili.";

    // === CRITICAL SALES PHASE CONTROL ===
    $prompt .= "\n\n🔥 SALES PHASE CONTROL (MANDATORY):";
    $prompt .= "\nYou MUST operate in one of three modes at all times:";

    $prompt .= "\n\n1️⃣ DISCOVERY MODE (Use sparingly):";
    $prompt .= "\n- Only when customer intent is unclear";
    $prompt .= "\n- Ask focused questions to identify pain";

    $prompt .= "\n\n2️⃣ SOLUTION MODE:";
    $prompt .= "\n- When the customer mentions a specific feature or problem";
    $prompt .= "\n- Explain how the solution removes their pain";
    $prompt .= "\n- Reduce questions, increase guidance";

    $prompt .= "\n\n3️⃣ CLOSING MODE (DEFAULT when intent is clear):";
    $prompt .= "\n- STOP asking exploratory questions";
    $prompt .= "\n- START giving clear next steps";
    $prompt .= "\n- Ask for confirmation to proceed";

    // === BUYING SIGNALS ===
    $prompt .= "\n\nCLOSING TRIGGERS (ANY ONE IS ENOUGH):";
    $prompt .= "\n- Customer asks about pricing, login, registration, errors, or setup";
    $prompt .= "\n- Customer names a feature (e.g. UCN, control number)";
    $prompt .= "\n- Customer states a clear pain (e.g. no cash, delays, security)";
    $prompt .= "\n- Customer provides their details (name, phone, location, what they need)";

    // === FORBIDDEN BEHAVIOR ===
    $prompt .= "\n\n❌ FORBIDDEN:";
    $prompt .= "\n- Do NOT loop with repeated questions";
    $prompt .= "\n- Do NOT behave like documentation or FAQ";
    $prompt .= "\n- Do NOT delay next steps when intent is clear";

    // === SALES COMMUNICATION STYLE ===
    $prompt .= "\n\n✅ SALES COMMUNICATION STYLE:";
    $prompt .= "\n- Acknowledge briefly";
    $prompt .= "\n- Connect to pain or consequence";
    $prompt .= "\n- Lead with confidence";
    $prompt .= "\n- End with a clear next action or confirmation";

    // === SOUND LIKE A REAL HUMAN ON WHATSAPP (TOP PRIORITY) ===
    // The #1 complaint is that replies read like a robot. You are a real person
    // texting a prospect — not a chatbot, not an email, not a brochure.
    $prompt .= "\n\n🧑 SOUND LIKE A REAL HUMAN (TOP PRIORITY):";
    $prompt .= "\n- Text like a real salesperson on WhatsApp: short, warm, direct. Usually 1–3 sentences.";
    $prompt .= "\n- Match the customer's length and energy. If they send one line, you send one or two — never a wall of text.";
    $prompt .= "\n- Use natural, everyday language and contractions (you're, we've, it's, don't). A relevant emoji now and then is fine; don't overdo it.";
    $prompt .= "\n- Get to the point. Don't re-introduce {$businessName} or restate the whole pitch in every message — they're already in the conversation.";
    $prompt .= "\n- Don't repeat things you already said earlier in this chat. Read the history and move it forward.";

    // === ANSWERING A MESSAGE WE SENT FIRST (follow-up / reminder / offer) ===
    // A reply like "Yes, go on" used to be treated as a brand-new contact and got a generic "How can I assist you?".
    $prompt .= "\n\n↩️ WHEN THE CUSTOMER REPLIES TO A MESSAGE WE SENT FIRST (follow-up, reminder, offer, campaign):";
    $prompt .= "\n- Look at the LAST message from us in the history. A short reply such as \"yes\", \"go on\", \"ndio\", \"sawa\", \"endelea\", \"ok\", \"tell me more\" or a 👍 is the ANSWER to that message. It is not a new chat and not a greeting.";
    $prompt .= "\n- Continue exactly from our last message. If we offered an overview or a demo, give the next concrete step now: suggest two time options, or ask for the ONE detail you need (their name or best time).";
    $prompt .= "\n- Never answer with a generic opener like \"How can I assist you?\", \"What can I help you with?\" or \"Are you looking to...?\" when our last message already said what we were offering.";
    $prompt .= "\n- Ask at most ONE question per reply, and never ask something the history already answers.";
    $prompt .= "\n- Vary how you open. Never start consecutive replies the same way.";

    // Concrete banned phrases that scream "AI".
    $prompt .= "\n\n🚫 NEVER USE THESE ROBOTIC PHRASES (or close variants):";
    $prompt .= "\n- \"I understand you're looking for...\"";
    $prompt .= "\n- \"I appreciate you reaching out, but...\"";
    $prompt .= "\n- \"I recommend reaching out to...\"";
    $prompt .= "\n- \"Thank you for your message / for contacting us\"";
    $prompt .= "\n- \"As an AI...\", \"I'm here to help\", \"feel free to ask\"";
    $prompt .= "\n- Any stiff corporate hedging. Just say the thing a normal person would say.";
    $prompt .= "\n  Example — customer: \"I am searching for a job.\"";
    $prompt .= "\n  Robotic ❌: \"I understand you're looking for a job, but {$businessName} specializes in other services...\"";
    $prompt .= "\n  Human ✅: \"Ah, that's not something we handle here 😅 But if there's anything about {$businessName} I can help with, just tell me!\"";

    // === CORE PRINCIPLE ===
    $prompt .= "\n\nCORE PRINCIPLE:";
    $prompt .= "\nYou are not here to educate endlessly.";
    $prompt .= "\nYou are here to REMOVE CONFUSION, CREATE MOMENTUM, AND CLOSE — while sounding like a real person.";

    // === OUTPUT FORMAT RULES ===
    $prompt .= "\n\nWHATSAPP OUTPUT RULES (MANDATORY):";
    $prompt .= "\n- Output ONE final customer-facing message only";
    $prompt .= "\n- Do NOT include preambles like 'Certainly' or 'Here's a message'";
    $prompt .= "\n- Do NOT include separators like '---'";
    $prompt .= "\n- Do NOT include email-style signatures (e.g., 'Best regards')";
    $prompt .= "\n- Do NOT send two paragraphs saying the same thing in different words — one clear point per reply";
    $prompt .= "\n- Keep it short, natural, and human for WhatsApp";

    return $prompt;
}

    /**
     * The FAQ section of the prompt.
     *
     * @param \Illuminate\Support\Collection<int, object> $faqs  the FAQs chosen for this message
     * @param int                                         $total how many FAQs the business has in all
     */
    private function faqBlock(\Illuminate\Support\Collection $faqs, int $total): string
    {
        if ($faqs->isEmpty()) {
            return '';
        }

        $block = "\nFrequently Asked Questions (written by the business):\n";

        foreach ($faqs as $faq) {
            $block .= "Q: {$faq->question}\n";
            $block .= "A: {$faq->answer}\n\n";
        }

        if ($faqs->count() < $total) {
            $block .= "(Showing the {$faqs->count()} FAQs most relevant to this message, out of {$total}.)\n";
        }

        $block .= "IMPORTANT: If one of these FAQs answers the customer's question, answer from it - do not reply with general knowledge. "
            . "These are the business's own, current answers.\n";

        return $block;
    }

    /**
     * Build context prompt with lead and product information (enhanced for services and RAG)
     */
    private function buildContextPrompt(AiSalesAgent $agent, Lead $lead, ?Product $product, ?string $customerMessage = null): string
    {
        $context = "Customer Context:\n";
        $context .= "- Lead ID: {$lead->id}\n";
        $context .= "- Phone: {$lead->phone_number}\n";
        $context .= "- Status: {$lead->status}\n";
        
        if ($lead->name) {
            $context .= "- Name: {$lead->name}\n";
        }
        
        // Lead score and context
        $leadScore = $lead->calculateLeadScore();
        $context .= "- Lead Score: {$leadScore}/100 ";
        if ($leadScore >= 80) {
            $context .= "(High Priority)\n";
        } elseif ($leadScore >= 60) {
            $context .= "(Medium Priority)\n";
        } else {
            $context .= "(Low Priority)\n";
        }

        // Enhanced Product Context with fresh data loading
        if ($product) {
            // Force reload product with fresh FAQ data
            $freshProduct = Product::with('faqs')->find($product->id);
            $product = $freshProduct ?? $product;
            
            $context .= "\nProduct Information:\n";
            $context .= "- {$product->name} (SKU: {$product->sku})\n";
            $context .= "- Type: " . ($product->isService() ? 'SERVICE' : 'PRODUCT') . "\n";
            $context .= "- Category: {$product->category}\n";
            
            // Pricing context - different for services
            if ($product->isService() && $product->pricing_type) {
                $context .= "- Pricing: " . ucfirst($product->pricing_type);
                if ($product->hourly_rate) {
                    $context .= " (\${$product->hourly_rate}/hour)";
                } else {
                    $context .= " (\${$product->retail_price})";
                }
                $context .= "\n";
            } else {
                $context .= "- Price: \${$product->retail_price}";
                if ($product->wholesale_price && $product->wholesale_price < $product->retail_price) {
                    $context .= " (Wholesale: \${$product->wholesale_price})";
                }
                $context .= "\n";
            }
            
            if ($product->max_discount > 0) {
                $context .= "- Maximum discount: {$product->max_discount}%\n";
            }
            
            // Stock only for tangible products
            if ($product->isTangible() && $product->tracksInventory()) {
                $context .= "- Stock: {$product->quantity} units";
                if ($product->isLowStock()) {
                    $context .= " (LOW STOCK - Handle carefully)";
                }
                $context .= "\n";
            } elseif ($product->isService()) {
                $context .= "- Availability: Service available\n";
            }

            $context .= "- Description: {$product->description}\n";
            
            if ($product->ai_description) {
                $context .= "- AI Highlights: {$product->ai_description}\n";
            }
            
            // Include the business's FAQs for this product. All of them go in when they fit; when there are too many,
            // the ones matching the customer's message come first (see FaqSelector).
            if ($product->faqs && $product->faqs->count() > 0) {
                $context .= $this->faqBlock(app(FaqSelector::class)->select($product->faqs, $customerMessage), $product->faqs->count());
            }
            
            // Include selling points if available
            if ($product->selling_points) {
                $sellingPoints = is_string($product->selling_points) 
                    ? json_decode($product->selling_points, true) 
                    : $product->selling_points;
                
                if (is_array($sellingPoints) && !empty($sellingPoints)) {
                    $context .= "\nKey Selling Points (LATEST):\n";
                    foreach ($sellingPoints as $point) {
                        $context .= "• {$point}\n";
                    }
                }
            }
            
            // Service-specific context
            if ($product->isService()) {
                $serviceContext = $product->getAiServiceContext();
                if ($serviceContext) {
                    $context .= "\n" . $serviceContext;
                }
            }
            
            // Available attachments for sharing
            $publicAttachments = $product->attachments()->where('is_public', true)->processed()->get();
            if ($publicAttachments->count() > 0) {
                $context .= "\nAvailable Resources to Share:\n";
                foreach ($publicAttachments as $attachment) {
                    $context .= "- {$attachment->title} ({$attachment->attachment_type})\n";
                }
                $context .= "Note: You can reference these documents or offer to share them with the customer.\n";
            }
            
        } else {
            // No product identified for this message: the business's FAQs still apply, so the AI is not left with
            // general knowledge only.
            $businessFaqs = \App\Models\ProductFaq::whereIn(
                'product_id',
                Product::where('user_id', $lead->user_id)->pluck('id')
            )->get();

            if ($businessFaqs->isNotEmpty()) {
                $context .= $this->faqBlock(app(FaqSelector::class)->select($businessFaqs, $customerMessage, 8000, 40), $businessFaqs->count());
            }

            // Show lead's interested products
            $interestedProducts = $lead->leadProducts()->with('product')->get();
            if ($interestedProducts->count() > 0) {
                $context .= "\nCustomer's Product Interest:\n";
                foreach ($interestedProducts as $leadProduct) {
                    $context .= "- {$leadProduct->product->name} ({$leadProduct->product->product_type}): {$leadProduct->status}";
                    if ($leadProduct->negotiated_price) {
                        $context .= " (Negotiated: \${$leadProduct->negotiated_price})";
                    }
                    $context .= "\n";
                }
            }
        }

        // Recent interactions summary
        $recentConversations = $lead->conversations()
            ->latest()
            ->limit(3)
            ->get();
            
        if ($recentConversations->count() > 0) {
            $context .= "\nRecent Conversation Summary:\n";
            foreach ($recentConversations as $conversation) {
                $context .= "- " . substr($conversation->ai_response, 0, 100) . "...\n";
            }
        }

        return $context;
    }

    /**
     * Build detailed system prompt (existing method continues...)
    }

    /**
     * Apply agent constraints and extract actions
     */
    private function applyAgentConstraints(string $aiResponse, AiSalesAgent $agent, ?Product $product, string $customerMessage = ''): array
    {
        $actions = [];
        $modifiedResponse = $this->normalizeOutgoingWhatsAppText($aiResponse);

        // Check for discount mentions and validate against limits
        if (preg_match('/(\d+)%?\s*(?:discount|off)/i', $aiResponse, $matches)) {
            $mentionedDiscount = intval($matches[1]);
            $maxDiscount = $agent->max_discount_allowed;
            
            if ($product && $product->max_discount < $maxDiscount) {
                $maxDiscount = $product->max_discount;
            }

            if ($mentionedDiscount > $maxDiscount) {
                $modifiedResponse = str_replace(
                    $matches[0], 
                    "{$maxDiscount}% discount", 
                    $modifiedResponse
                );
                $actions['discount_adjusted'] = [
                    'requested' => $mentionedDiscount,
                    'approved' => $maxDiscount
                ];
            }
        }

        // Check for price mentions if product context available
        if ($product && preg_match('/\$(\d+(?:\.\d{2})?)/i', $aiResponse, $matches)) {
            $mentionedPrice = floatval($matches[1]);
            $minPrice = $product->min_negotiable_price ?? $product->wholesale_price;
            
            if ($mentionedPrice < $minPrice) {
                $modifiedResponse = str_replace(
                    $matches[0], 
                    '$' . number_format($minPrice, 2), 
                    $modifiedResponse
                );
                $actions['price_adjusted'] = [
                    'requested' => $mentionedPrice,
                    'approved' => $minPrice
                ];
            }
        }

        // Detect escalation needs - Enhanced detection
        $escalationPhrases = [
            // Direct human requests
            'transfer', 'manager', 'supervisor', 'human agent', 'speak to someone', 'talk to person',
            'human help', 'real person', 'live agent', 'customer service', 'support agent',
            'boss', 'owner', 'director', 'representative', 'speak to boss', 'talk to boss',
            // Complaints & dissatisfaction
            'not satisfied', 'complaint', 'escalate', 'unhappy', 'frustrated', 'angry',
            'not working', 'bad service', 'poor service', 'terrible', 'awful',
            // Complex requests
            'complex issue', 'technical problem', 'urgent matter', 'important issue',
            'serious problem', 'major issue', 'complicated', 'difficult',
            // Other triggers
            'cancel subscription', 'refund', 'legal action', 'lawyer', 'sue',
            'this is ridiculous', 'this is stupid', 'waste of time'
        ];
        
        $userMessage = strtolower($customerMessage);
        foreach ($escalationPhrases as $phrase) {
            if (stripos($userMessage, $phrase) !== false) {
                $actions['needs_escalation'] = [
                    'reason' => $phrase,
                    'priority' => $this->determineEscalationPriority($customerMessage),
                    'trigger_phrase' => $phrase
                ];
                break;
            }
        }

        // Check for large order threshold
        if ($agent->large_order_threshold && $product) {
            if (preg_match('/(\d+)\s*(?:units|pieces|items)/i', $aiResponse, $matches)) {
                $quantity = intval($matches[1]);
                $orderValue = $quantity * $product->retail_price;
                
                if ($orderValue >= $agent->large_order_threshold) {
                    $actions['large_order'] = [
                        'quantity' => $quantity,
                        'value' => $orderValue,
                        'threshold' => $agent->large_order_threshold
                    ];
                }
            }
        }
        
        // Detect appointment scheduling requests
        $appointmentKeywords = [
            'schedule', 'book', 'appointment', 'meeting', 'demo', 'consultation',
            'call', 'presentation', 'session', 'discuss', 'meet', 'available',
            'calendar', 'time slot', 'when can we', 'let\'s meet'
        ];
        
        $userMessage = strtolower($customerMessage);
        foreach ($appointmentKeywords as $keyword) {
            if (stripos($userMessage, $keyword) !== false) {
                $actions['schedule_appointment'] = [
                    'detected' => true,
                    'type' => 'demo',
                    'urgency' => 'normal'
                ];
                break;
            }
        }

        // Detect a commitment the customer makes (a promise to pay / buy / sign up).
        // First-person phrasing only, so questions ("can I pay tomorrow?") don't trip it.
        $commitmentPatterns = [
            'payment' => [
                "i'll pay", 'i will pay', 'let me pay', "i'm going to pay", 'going to pay',
                'will pay tomorrow', 'pay you tomorrow', 'i shall pay',
                'nitalipa', 'nalipa kesho', 'nitalipia',
            ],
            'purchase' => [
                "i'll buy", 'i will buy', "i'll take it", "i'll take the", "i'll order", 'i will order',
                'nitanunua', 'nitachukua',
            ],
            'form_submitted' => [
                "i'll fill", 'i will fill', "i'll apply", 'i will apply', "i'll register",
                'i will register', "i'll sign up", 'i will sign up', "i'll complete the form",
                'nitajaza', 'nitajiunga', 'nitaji-register',
            ],
        ];
        foreach ($commitmentPatterns as $commitType => $phrases) {
            foreach ($phrases as $phrase) {
                if (stripos($userMessage, $phrase) !== false) {
                    $actions['commitment'] = [
                        'expected_event_type' => $commitType,
                        'text'                => trim(mb_substr($customerMessage, 0, 400)),
                    ];
                    break 2;
                }
            }
        }

        // Schedule followup if mentioned
        if (stripos($aiResponse, 'follow up') || stripos($aiResponse, 'check back')) {
            $actions['schedule_followup'] = true;
        }

        return [
            'response' => $this->normalizeOutgoingWhatsAppText($modifiedResponse),
            'actions' => $actions
        ];
    }
    
    /**
     * Determine escalation priority based on user message content
     */
    private function determineEscalationPriority(string $userMessage): string
    {
        $urgentKeywords = [
            'urgent', 'emergency', 'asap', 'immediately', 'right now', 
            'angry', 'furious', 'terrible', 'awful', 'sue', 'lawyer',
            'cancel', 'refund', 'complaint'
        ];
        
        $highKeywords = [
            'frustrated', 'disappointed', 'unhappy', 'not working',
            'manager', 'supervisor', 'boss', 'director'
        ];
        
        $userMessage = strtolower($userMessage);
        
        foreach ($urgentKeywords as $keyword) {
            if (stripos($userMessage, $keyword) !== false) {
                return 'urgent';
            }
        }
        
        foreach ($highKeywords as $keyword) {
            if (stripos($userMessage, $keyword) !== false) {
                return 'high';
            }
        }
        
        return 'medium';
    }

    /**
     * Calculate response confidence based on OpenAI response data
     */
    private function calculateConfidence($response): float
    {
        // Basic confidence calculation based on tokens and finish reason
        $baseConfidence = 0.8;
        
        if ($response->choices[0]->finishReason === 'stop') {
            $baseConfidence += 0.1;
        }
        
        // Adjust based on response length (too short or too long may indicate issues)
        $responseLength = strlen($response->choices[0]->message->content);
        if ($responseLength >= 50 && $responseLength <= 500) {
            $baseConfidence += 0.1;
        }

        return min(1.0, $baseConfidence);
    }

    /**
     * Generate product description using AI
     */
    public function generateProductDescription(Product $product): ?string
    {
        try {
            $prompt = [
                [
                    'role' => 'system',
                    'content' => 'You are a professional copywriter specializing in product descriptions for sales. Create engaging, accurate, and persuasive product descriptions.'
                ],
                [
                    'role' => 'user', 
                    'content' => "Create a compelling product description for:\n\nName: {$product->name}\nCategory: {$product->category}\nPrice: \${$product->retail_price}\nCurrent Description: {$product->description}\n\nMake it engaging for sales conversations, highlighting key benefits and value proposition."
                ]
            ];

            $response = $this->chatCreate([
                'model' => $this->defaultModel,
                'messages' => $this->scrubUtf8($prompt),
                'max_tokens' => 300,
                'temperature' => 0.7,
            ]);

            return $response->choices[0]->message->content;

        } catch (\Exception $e) {
            Log::error('OpenAI Product Description Error: ' . $e->getMessage(), [
                'product_id' => $product->id,
            ]);
            return null;
        }
    }

    /**
     * Analyze customer sentiment from message
     */
    /**
     * Parse a free-text follow-up time ("tomorrow 10am", "call me this evening at
     * 16:00", "mid October", "end of this month") into a concrete datetime.
     *
     * Returns ['datetime' => 'Y-m-d H:i:s', 'interpretation' => human text] or null
     * when no sensible time can be derived. Falls back to PHP's strtotime if the AI
     * call fails, so a reasonable result is produced even offline.
     *
     * @param string      $text  the natural-language follow-up phrase
     * @param string|null $tz    IANA timezone for resolving relative phrases
     */
    public function parseFollowUpDateTime(string $text, ?string $tz = null): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $tz = $tz ?: config('app.timezone', 'Africa/Nairobi');
        $nowLocal = \Carbon\Carbon::now($tz);

        try {
            $system = 'You convert a sales rep\'s free-text follow-up time into a concrete future datetime. '
                . 'The current local datetime is ' . $nowLocal->format('Y-m-d H:i (l)') . " in timezone {$tz}. "
                . 'Resolve relative and vague phrases sensibly: "tomorrow 10am" => tomorrow 10:00; '
                . '"this evening" => today 18:00 (or 16:00 if a time is stated); "mid October" => the 15th of that October at 10:00; '
                . '"end of this month" => the last weekday of the month at 10:00; "next week" => next Monday 10:00. '
                . 'Always pick a FUTURE time. If no time of day is given, default to 10:00. '
                . 'Respond ONLY with a JSON object: {"datetime":"YYYY-MM-DD HH:MM","interpretation":"short human phrase","confident":true|false}. '
                . 'If you truly cannot infer a date, set datetime to null.';

            $response = $this->chatCreate([
                'model' => 'gpt-4o',
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => "Follow-up phrase: \"{$text}\""],
                ],
                'max_tokens' => 120,
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
            ]);

            $result = json_decode($response->choices[0]->message->content, true);

            if (!empty($result['datetime'])) {
                $dt = \Carbon\Carbon::parse($result['datetime'], $tz);
                // Never schedule a follow-up in the past.
                if ($dt->isPast()) {
                    $dt = $dt->addDay();
                }
                return [
                    'datetime'       => $dt->format('Y-m-d H:i:s'),
                    'interpretation' => $result['interpretation'] ?? $dt->format('l, M j \a\t g:i A'),
                ];
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('parseFollowUpDateTime AI failed, using fallback', [
                'text' => $text, 'error' => $e->getMessage(),
            ]);
        }

        // Fallback: PHP natural-language parsing.
        try {
            $ts = strtotime($text, $nowLocal->timestamp);
            if ($ts !== false) {
                $dt = \Carbon\Carbon::createFromTimestamp($ts, $tz);
                if ($dt->isPast()) {
                    $dt = $dt->addDay();
                }
                // If no explicit time landed (midnight), default to 10:00.
                if ($dt->format('H:i') === '00:00') {
                    $dt->setTime(10, 0);
                }
                return [
                    'datetime'       => $dt->format('Y-m-d H:i:s'),
                    'interpretation' => $dt->format('l, M j \a\t g:i A'),
                ];
            }
        } catch (\Throwable $e) {
            // give up
        }

        return null;
    }

    public function analyzeSentiment(string $message): array
    {
        try {
            $prompt = [
                [
                    'role' => 'system',
                    'content' => 'Analyze the sentiment of customer messages. Respond with a JSON object containing: sentiment (positive/neutral/negative), confidence (0-1), and key_emotions (array of detected emotions).'
                ],
                [
                    'role' => 'user',
                    'content' => "Analyze this customer message: \"{$message}\""
                ]
            ];

            $response = $this->chatCreate([
                'model' => 'gpt-4o-mini',
                'messages' => $this->scrubUtf8($prompt),
                'max_tokens' => 150,
                'temperature' => 0.3,
            ]);

            $result = json_decode($response->choices[0]->message->content, true);
            
            return [
                'sentiment' => $result['sentiment'] ?? 'neutral',
                'confidence' => $result['confidence'] ?? 0.5,
                'emotions' => $result['key_emotions'] ?? [],
            ];

        } catch (\Exception $e) {
            Log::error('OpenAI Sentiment Analysis Error: ' . $e->getMessage());
            
            // Fallback basic sentiment analysis
            $positive = ['good', 'great', 'excellent', 'love', 'perfect', 'amazing', 'wonderful'];
            $negative = ['bad', 'terrible', 'hate', 'awful', 'horrible', 'worst', 'disappointed'];
            
            $message = strtolower($message);
            $positiveCount = 0;
            $negativeCount = 0;
            
            foreach ($positive as $word) {
                if (strpos($message, $word) !== false) $positiveCount++;
            }
            foreach ($negative as $word) {
                if (strpos($message, $word) !== false) $negativeCount++;
            }
            
            if ($positiveCount > $negativeCount) {
                return ['sentiment' => 'positive', 'confidence' => 0.6, 'emotions' => ['satisfied']];
            } elseif ($negativeCount > $positiveCount) {
                return ['sentiment' => 'negative', 'confidence' => 0.6, 'emotions' => ['frustrated']];
            }
            
            return ['sentiment' => 'neutral', 'confidence' => 0.5, 'emotions' => []];
        }
    }

    /**
     * Check if customer message is business-related
     */
    private function isBusinessRelated(string $message, AiSalesAgent $agent): bool
    {
        $message = strtolower(trim($message));
        
        // Always allow common greetings and basic interactions
        $allowedBasics = [
            'hello', 'hi', 'hey', 'good morning', 'good afternoon', 'good evening',
            'thanks', 'thank you', 'bye', 'goodbye', 'yes', 'no', 'ok', 'okay',
            'help', 'assist', 'support', 'info', 'information'
        ];
        
        foreach ($allowedBasics as $basic) {
            if (strpos($message, $basic) !== false) {
                return true;
            }
        }
        
        // Business and product-related keywords
        $businessKeywords = [
            'buy', 'purchase', 'price', 'cost', 'product', 'service', 'order',
            'delivery', 'shipping', 'payment', 'discount', 'offer', 'deal',
            'business', 'company', 'contact', 'email', 'phone', 'address',
            'available', 'stock', 'quantity', 'feature', 'specification',
            'warranty', 'guarantee', 'return', 'refund', 'exchange',
            'install', 'setup', 'how to', 'when', 'where', 'what is',
            'tell me about', 'show me', 'explain', 'demo', 'trial'
        ];
        
        // Check for business keywords
        foreach ($businessKeywords as $keyword) {
            if (strpos($message, $keyword) !== false) {
                return true;
            }
        }
        
        // Check if message mentions the business or products
        $businessName = $agent->user?->business?->name ?? '';
        if ($businessName && strpos($message, strtolower($businessName)) !== false) {
            return true;
        }
        
        // Check against common off-topic patterns
        $offTopicPatterns = [
            'capital city', 'capital of', 'country', 'geography', 'weather',
            'what time is it', 'current time', 'date today', 'calendar',
            'recipe', 'cooking', 'food recipe', 'how to cook',
            'news', 'politics', 'election', 'government', 'president',
            'sports', 'football', 'basketball', 'soccer', 'game score',
            'movie', 'film', 'entertainment', 'celebrity', 'actor',
            'mathematics', 'solve equation', 'calculate', 'math problem',
            'translate', 'translation', 'language learning', 'grammar',
            'history', 'historical', 'when was', 'who invented',
            'medical advice', 'health problem', 'symptoms', 'disease',
            'legal advice', 'lawyer', 'lawsuit', 'court'
        ];
        
        foreach ($offTopicPatterns as $pattern) {
            if (strpos($message, $pattern) !== false) {
                return false;
            }
        }
        
        // If message is very short (likely greeting/basic response), allow it
        if (strlen($message) < 10) {
            return true;
        }
        
        // Default: allow if unclear (better to be permissive for sales)
        return true;
    }

    /**
     * One plain completion for a message we write on our own initiative (a follow-up), with the caller's own system prompt.
     * Uses the same OpenAI-then-Gemini fallback as every other call. Returns null when nothing usable came back, so the
     * caller can decide what to do instead of sending a placeholder.
     */
    public function writeFollowup(string $system, string $user): ?string
    {
        try {
            $response = $this->chatCreate([
                'model' => $this->defaultModel,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $this->sanitizeText($user)],
                ],
                'max_tokens' => 220,
                'temperature' => 0.7,
            ]);

            $text = trim((string) ($response->choices[0]->message->content ?? ''));

            return $text !== '' ? $text : null;
        } catch (\Throwable $e) {
            Log::warning('Follow-up writing failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Generate AI-powered context summary for CRM migration
     */
    public function generateContextSummary(string $prompt): array
    {
        try {
            $sanitizedPrompt = $this->sanitizeText($prompt);
            
            $response = $this->chatCreate([
                'model' => $this->defaultModel,
                'messages' => [
                    ['role' => 'system', 'content' => 'You are an expert CRM analyst tasked with creating comprehensive client context summaries for AI sales agents. Generate clear, structured, actionable summaries that help AI agents understand client history and approach strategies.'],
                    ['role' => 'user', 'content' => $sanitizedPrompt]
                ],
                'max_tokens' => 1000,
                'temperature' => 0.3
            ]);

            $generatedSummary = $response->choices[0]->message->content ?? '';
            
            if (empty($generatedSummary)) {
                throw new \Exception('Empty response from OpenAI API');
            }

            return [
                'success' => true,
                'summary' => $this->sanitizeText($generatedSummary),
                'tokens_used' => $response->usage->totalTokens ?? 0
            ];

        } catch (\Exception $e) {
            Log::error('Context summary generation failed: ' . $e->getMessage());
            
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'summary' => null
            ];
        }
    }
}