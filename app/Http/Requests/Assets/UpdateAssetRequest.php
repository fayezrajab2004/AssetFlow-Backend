<?php

namespace App\Http\Requests\Assets;

use App\Enums\AssetStatus;
use App\Models\Asset;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()?->role !== 'maintenance_manager') {
            return false;
        }

        Asset::query()
            ->where('organization_id', $this->organizationId())
            ->findOrFail($this->assetId());

        return true;
    }

    public function rules(): array
    {
        $organizationId = $this->organizationId();

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('assets', 'code')
                    ->ignore($this->assetId())
                    ->where(
                        fn (Builder $query) => $query->where(
                            'organization_id',
                            $organizationId,
                        ),
                    ),
            ],
            'type' => ['sometimes', 'required', 'string', 'max:100'],
            'site_id' => [
                'sometimes',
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
            'status' => [
                'sometimes',
                'required',
                Rule::enum(AssetStatus::class),
            ],
            'description' => ['sometimes', 'nullable', 'string'],
            'manufacturer' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'serial_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],
            'organization_id' => ['prohibited'],
        ];
    }

    private function organizationId(): int
    {
        return (int) $this->user()->organization_id;
    }

    private function assetId(): int
    {
        $asset = $this->route('asset');

        return $asset instanceof Asset
            ? (int) $asset->getKey()
            : (int) $asset;
    }
}
