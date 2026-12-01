<?php

namespace App\Http\Requests;

use App\Enums\ImageQuality;
use App\Enums\ImageSize;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateImageRequest extends FormRequest
{
    public const PROMPT_MAX_LENGTH = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:'.self::PROMPT_MAX_LENGTH],
            'size' => ['required', Rule::enum(ImageSize::class)],
            'quality' => ['required', Rule::enum(ImageQuality::class)],
            'reference_images' => ['nullable', 'array', 'max:'.self::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['nullable', 'url:http,https', 'max:2048'],
            // Issued with the form; re-submitting the same key never starts a second generation.
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'reference_images.*' => 'reference image URL',
        ];
    }

    /**
     * Validated input, normalized: enums resolved and empty reference URL fields dropped.
     *
     * @return array{prompt: string, size: ImageSize, quality: ImageQuality, reference_images: list<string>}
     */
    public function payload(): array
    {
        $data = $this->validated();

        return [
            'prompt' => trim($data['prompt']),
            'size' => ImageSize::from($data['size']),
            'quality' => ImageQuality::from($data['quality']),
            'reference_images' => array_values(array_filter($data['reference_images'] ?? [])),
        ];
    }
}
