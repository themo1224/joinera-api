<?php

namespace App\Http\Requests;

use App\Enums\MatchStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMatchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in([
                MatchStatus::Proposed->value,
                MatchStatus::Review->value,
                MatchStatus::Queued->value,
                MatchStatus::Skipped->value,
            ])],
            'userId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'source' => ['sometimes', 'nullable', 'string', Rule::in([
                'ausbildung.de',
                'azubiyo',
                'arbeitsagentur.de',
            ])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            // When true, proposed list includes weak / adjacent-ladder rows below the default floor.
            'includeWeak' => ['sometimes', 'boolean'],
        ];
    }
}
