<?php

namespace App\Http\Controllers;

use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use App\Http\Requests\GenerateImageRequest;
use App\Models\Order;
use App\Services\DuplicateOrderException;
use App\Services\ImageGenerationManager;
use App\Services\InsufficientBalanceException;
use App\Services\Pixelforge\PixelforgeException;
use App\Services\Pixelforge\PricingCache;
use App\Services\PriceUnavailableException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ImageGenerationController extends Controller
{
    /** Session key holding an idempotency key that must be reused (the last attempt got no response). */
    private const RETRY_KEY = 'generate.retry_idempotency_key';

    public function __construct(private readonly ImageGenerationManager $generations) {}

    public function create(Request $request, PricingCache $pricing): Response
    {
        return Inertia::render('Generate', [
            'sizes' => ImageSize::options(),
            'qualities' => ImageQuality::options(),
            'defaults' => [
                'size' => ImageSize::DEFAULT->value,
                'quality' => ImageQuality::DEFAULT->value,
            ],
            'limits' => [
                'promptMaxLength' => GenerateImageRequest::PROMPT_MAX_LENGTH,
                'maxReferenceImages' => GenerateImageRequest::MAX_REFERENCE_IMAGES,
            ],
            // Loaded right after the page renders (Inertia deferred prop), from the file cache when warm,
            // so a slow or unavailable Pixelforge never delays the page. Null if pricing can't be fetched.
            'pricing' => Inertia::defer(function () use ($pricing) {
                try {
                    return $pricing->get();
                } catch (PixelforgeException $e) {
                    Log::warning('Could not fetch Pixelforge pricing', ['code' => $e->errorCode, 'status' => $e->httpStatus]);

                    return null;
                }
            }),
            'idempotencyKey' => fn () => $request->session()->get(self::RETRY_KEY) ?? (string) Str::uuid(),
        ]);
    }

    public function store(GenerateImageRequest $request): RedirectResponse
    {
        try {
            $this->generations->start($request->user(), $request->payload(), $request->validated('idempotency_key'));
        } catch (InsufficientBalanceException) {
            $request->session()->forget(self::RETRY_KEY);

            // Own key: the page shows it in a popup with a "Top up" button.
            throw ValidationException::withMessages(['balance' => 'Not enough balance. Please top-up.']);
        } catch (PriceUnavailableException) {
            $request->session()->forget(self::RETRY_KEY);

            throw ValidationException::withMessages(['generation' => "We couldn't check the price right now. Please try again in a moment."]);
        } catch (DuplicateOrderException) {
            $request->session()->forget(self::RETRY_KEY);

            throw ValidationException::withMessages([
                // Own key: the page shows it in a popup instead of the error banner.
                'duplicate' => "You've already sent a request with exactly these settings. Change the prompt or settings to generate another image.",
            ]);
        } catch (\InvalidArgumentException) {
            $request->session()->forget(self::RETRY_KEY);

            throw ValidationException::withMessages(['generation' => 'This form has expired. Please submit it again.']);
        } catch (PixelforgeException $e) {
            if ($e->isAmbiguous()) {
                // Keep the key: re-submitting replays the same generation instead of creating a second one.
                $request->session()->put(self::RETRY_KEY, $request->validated('idempotency_key'));
            } else {
                $request->session()->forget(self::RETRY_KEY);
            }

            throw ValidationException::withMessages($this->errorMessages($e));
        }

        $request->session()->forget(self::RETRY_KEY);

        return back()->with('status', 'Generation started. It usually takes 10–40 seconds.');
    }

    /**
     * POST /generations/{order}/retry — retry a failed generation (JSON).
     */
    public function retry(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);

        try {
            $order = $this->generations->retry($order);
        } catch (\LogicException) {
            return response()->json(['error' => ['message' => 'Only failed generations can be retried.']], 409);
        } catch (InsufficientBalanceException) {
            return response()->json(['error' => ['code' => 'insufficient_balance', 'message' => 'Not enough balance. Please top-up.']], 402);
        } catch (PriceUnavailableException) {
            return response()->json(['error' => ['code' => 'price_unavailable', 'message' => "We couldn't check the price right now. Please try again in a moment."]], 503);
        } catch (PixelforgeException $e) {
            $message = collect($this->errorMessages($e))->flatten()->first();

            return response()->json(['error' => ['code' => $e->errorCode, 'message' => $message]], $e->isRetryable() ? 503 : 422);
        }

        return response()->json(['data' => ['order_id' => $order->id, 'id' => $order->generation_id, 'status' => $order->generation_status]], 202);
    }

    /**
     * Turn a Pixelforge error into form errors the user can act on.
     *
     * @return array<string, string|list<string>>
     */
    private function errorMessages(PixelforgeException $e): array
    {
        return match ($e->errorCode) {
            PixelforgeException::CONTENT_POLICY_VIOLATION => ['prompt' => 'This prompt was rejected by the content policy. Please rephrase it.'],
            PixelforgeException::VALIDATION_FAILED => collect($e->errors)
                ->mapWithKeys(fn (array $messages, string $field) => [
                    (in_array(Str::before($field, '.'), ['prompt', 'size', 'quality', 'reference_images'], true) ? $field : 'generation') => $messages,
                ])
                ->whenEmpty(fn ($errors) => $errors->put('generation', $e->getMessage()))
                ->all(),
            PixelforgeException::RATE_LIMIT_EXCEEDED,
            PixelforgeException::CONCURRENCY_LIMIT_EXCEEDED,
            PixelforgeException::OVERLOADED => ['generation' => 'The image generator is busy right now. Please try again in a few seconds.'],
            PixelforgeException::DAILY_LIMIT_EXCEEDED => ['generation' => 'The daily image generation limit has been reached. Please try again tomorrow.'],
            PixelforgeException::CONNECTION_FAILED => ['generation' => "We couldn't confirm your request. Submit again — you won't be charged twice."],
            PixelforgeException::IDEMPOTENCY_KEY_REUSED => ['generation' => 'This form was already submitted with different values. Please submit it again.'],
            default => $this->unexpected($e),
        };
    }

    /**
     * @return array<string, string>
     */
    private function unexpected(PixelforgeException $e): array
    {
        Log::error('Pixelforge request failed', ['code' => $e->errorCode, 'status' => $e->httpStatus, 'message' => $e->getMessage()]);

        return ['generation' => 'Image generation is unavailable right now. Please try again later.'];
    }
}
