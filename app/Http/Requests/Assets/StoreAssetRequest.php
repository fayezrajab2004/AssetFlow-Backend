<?php

namespace App\Http\Requests\Assets;

use App\Enums\AssetStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        $organizationId = $this->user()?->organization_id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required',
                'string',
                'max:100',
                Rule::unique('assets', 'code')
                    ->where(
                        fn (Builder $query) => $query->where(
                            'organization_id',
                            $organizationId,
                        ),
                    ),
            ],
            'type' => ['required', 'string', 'max:100'],
            'site_id' => [
                'required',
                'integer',
                Rule::exists('sites', 'id')
                    ->where(
                        fn (Builder $query) => $query->where(
                            'organization_id',
                            $organizationId,
                        ),
                    ),
            ],
            'status' => ['required', Rule::enum(AssetStatus::class)],
            'description' => ['nullable', 'string'],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'organization_id' => ['prohibited'],
        ];
    }
}
