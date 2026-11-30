<?php

namespace Alareqi\FilamentAiAssistant;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** @internal Structured failures for the assistant's native form tools. */
final class FormTargetException extends ValidationException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $candidates = [],
    ) {
        $validator = Validator::make([], []);
        $validator->errors()->add('assistant', $message);

        parent::__construct($validator);
    }
}
