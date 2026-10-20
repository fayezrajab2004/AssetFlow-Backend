<?php

namespace Database\Factories;

use App\Enums\IssueStatus;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/**
 * @extends Factory<Issue>
 */
class IssueFactory extends Factory
{
    protected $model = Issue::class;

    public function definition(): array
    {
        return [
            'description' => fake()->sentence(14),
            'status' => IssueStatus::Reported,
        ];
    }

    public function forReporter(User $reporter, Asset $asset): static
    {
        if ((int) $reporter->organization_id !== (int) $asset->organization_id) {
            throw new InvalidArgumentException(
                'The reporter and asset must belong to the same organization.',
            );
        }

        return $this->state(fn () => [
            'organization_id' => $reporter->organization_id,
            'asset_id' => $asset->id,
            'reported_by' => $reporter->id,
        ]);
    }
}
