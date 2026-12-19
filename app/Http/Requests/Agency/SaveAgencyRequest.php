<?php

namespace App\Http\Requests\Agency;

use App\Enums\AgencySector;
use App\Enums\Status;
use App\Models\Agency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class SaveAgencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $office = $this->integer('organizational_unit_id') ?: null;
        $agency = $this->route('agency');

        // The office it is in now (when editing) and the office it will be in.
        return $this->user()->can('saveIn', [Agency::class, $office])
            && ($agency === null || $this->user()->can('saveIn', [Agency::class, $agency->organizational_unit_id]));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'organizational_unit_id' => ['nullable', 'integer', Rule::exists('organizational_units', 'id')->where('plantilla_only', false)],
            'sector' => ['required', new Enum(AgencySector::class)],
            'name' => ['required', 'string', 'max:255', Rule::unique('agencies', 'name')->ignore($this->route('agency'))],
            'contact_no' => ['nullable', 'string', 'max:255'],
            'status' => ['required', new Enum(Status::class)],
            'contacts' => ['array', 'max:20'],
            'contacts.*.role' => ['required', Rule::in(['head', 'hrmo'])],
            'contacts.*.name' => ['required', 'string', 'max:255'],
            'contacts.*.position_title' => ['nullable', 'string', 'max:255'],
            'contacts.*.contact_nos' => ['nullable', 'string', 'max:255'],
            'contacts.*.emails' => ['nullable', 'string', 'max:500'],
            'contacts.*.is_current' => ['boolean'],
        ];
    }
}
