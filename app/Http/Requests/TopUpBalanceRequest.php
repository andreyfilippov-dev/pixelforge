<?php

namespace App\Http\Requests;

use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;

class TopUpBalanceRequest extends FormRequest
{
    /** Smallest and largest amount accepted in a single top-up, in micro-units (0.01 and 10,000.00). */
    public const MIN_MICROS = 10_000;

    public const MAX_MICROS = 10_000_000_000;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Accept "10,99" as well as "10.99" and ignore surrounding whitespace.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('amount')) || is_numeric($this->input('amount'))) {
            $this->merge(['amount' => str_replace(',', '.', trim((string) $this->input('amount')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Positive decimal with at most two fractional digits, e.g. 5, 10.9, 10.99
            'amount' => ['required', 'string', 'regex:/^\d{1,7}(\.\d{1,2})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.regex' => 'Enter a positive amount with at most two decimal places, e.g. 10.99.',
        ];
    }

    public function after(): array
    {
        return [
            function ($validator) {
                if ($validator->errors()->has('amount')) {
                    return;
                }

                $micros = $this->amountInMicros();

                if ($micros < self::MIN_MICROS || $micros > self::MAX_MICROS) {
                    $validator->errors()->add('amount', sprintf(
                        'The amount must be between %s and %s.',
                        number_format((float) Money::toDecimal(self::MIN_MICROS), 2),
                        number_format((float) Money::toDecimal(self::MAX_MICROS), 2),
                    ));
                }
            },
        ];
    }

    /**
     * The amount in micro-units (× 1,000,000), using string arithmetic (no floats): "10.99" -> 10990000.
     */
    public function amountInMicros(): int
    {
        return Money::fromDecimal((string) $this->input('amount'));
    }
}
