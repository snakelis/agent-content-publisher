<?php

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

class WorkerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->isMethod('GET') && $this->route('operation') === 'asset') {
            $this->merge(['attempt' => $this->header('X-Publisher-Attempt'), 'lease_token' => $this->header('X-Publisher-Lease')]);
        }
    }

    public function rules(): array
    {
        $op = $this->route('operation');
        $credentials = ['attempt' => ['required', 'integer', 'min:1'], 'lease_token' => ['required', 'string', 'size:64']];

        return match ($op) {
            'heartbeat' => ['revision' => ['required', 'string', 'max:100'], 'capabilities' => ['required', 'array', 'max:12'], 'capabilities.*' => ['string', 'max:40']],
            'result' => $credentials + ['status' => ['required', 'in:succeeded,failed,unknown,needs_human,needs_review'], 'phase' => ['required', 'in:not_submitted,submission_started,confirmed,unknown'], 'result' => ['sometimes', 'array'], 'error_code' => ['sometimes', 'string', 'max:64']],
            'checkpoint' => $credentials + ['import_review' => ['sometimes', 'array:paragraph,source_chars,editor_chars,paragraph_chars,matched_through', 'size:5'],
                'import_review.paragraph' => ['required_with:import_review', 'integer', 'min:1'],
                'import_review.source_chars' => ['required_with:import_review', 'integer', 'min:1'],
                'import_review.editor_chars' => ['required_with:import_review', 'integer', 'min:1'],
                'import_review.paragraph_chars' => ['required_with:import_review', 'integer', 'min:1'],
                'import_review.matched_through' => ['required_with:import_review', 'integer', 'min:0']],
            'asset' => $credentials,
            'qr' => $credentials + ['qr' => ['required', 'file', 'mimes:png', 'max:1024']],
            default => [],
        };
    }
}
