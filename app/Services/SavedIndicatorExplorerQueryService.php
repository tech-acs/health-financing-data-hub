<?php

namespace App\Services;

use App\Models\SavedIndicatorExplorerQuery;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SavedIndicatorExplorerQueryService
{
    public function __construct(private readonly IndicatorExplorerService $explorer) {}

    /** @return Collection<int, SavedIndicatorExplorerQuery> */
    public function list(User $user): Collection
    {
        $this->authorize($user);

        return SavedIndicatorExplorerQuery::query()->where('user_id', $user->id)->latest()->get();
    }

    /** @param array<string, mixed> $filters */
    public function save(User $user, string $name, array $filters): SavedIndicatorExplorerQuery
    {
        $this->authorize($user);
        $validated = $this->validated($name, $filters);
        $result = $this->explorer->query($user);
        if (! $result->available) {
            throw ValidationException::withMessages(['filters' => $result->reason ?? 'Explorer evidence is unavailable.']);
        }
        foreach ([
            'period' => $result->periods,
            'geography' => $result->geographies,
            'domain' => $result->domains,
            'disease' => $result->diseases,
        ] as $key => $available) {
            if (isset($filters[$key]) && ! in_array($filters[$key], $available, true)) {
                throw ValidationException::withMessages(['filters.'.$key => 'This explorer filter is not currently available.']);
            }
        }
        foreach ($filters['indicators'] ?? [] as $indicator) {
            if (! in_array($indicator, $result->indicators, true)) {
                throw ValidationException::withMessages(['filters.indicators' => 'This indicator is not currently available.']);
            }
        }

        return SavedIndicatorExplorerQuery::query()->create([
            'user_id' => $user->id,
            'country_code' => config('health_financing.instance.country_code'),
            'name' => $validated['name'],
            'filters' => $validated['filters'],
        ]);
    }

    public function update(User $user, int $queryId, string $name): SavedIndicatorExplorerQuery
    {
        $this->authorize($user);
        $validated = $this->validated($name, []);
        $query = $this->owned($user, $queryId);
        $query->update(['name' => $validated['name']]);

        return $query->refresh();
    }

    public function delete(User $user, int $queryId): void
    {
        $this->authorize($user);
        $this->owned($user, $queryId)->delete();
    }

    /** @return array{filters: array<string, mixed>, unavailable_indicators: list<string>, reason: ?string} */
    public function restore(User $user, int $queryId): array
    {
        $this->authorize($user);
        $owned = $this->owned($user, $queryId);
        $filters = (array) ($owned->filters ?? []);
        $result = $this->explorer->query($user, $filters);
        $requested = $filters['indicators'] ?? [];
        $unavailable = array_values(array_diff((array) $requested, $result->indicators));
        if ($unavailable !== []) {
            $filters['indicators'] = array_values(array_diff((array) $requested, $unavailable));
        }

        return [
            'filters' => $filters,
            'unavailable_indicators' => $unavailable,
            'reason' => $result->reason,
        ];
    }

    /** @return array{name: string, filters: array<string, mixed>} */
    private function validated(string $name, array $filters): array
    {
        $validated = Validator::make(['name' => $name, 'filters' => $filters], [
            'name' => ['required', 'string', 'max:100'],
            'filters' => ['array'],
            'filters.period' => ['sometimes', 'string', 'max:100'],
            'filters.geography' => ['sometimes', 'string', 'max:100'],
            'filters.domain' => ['sometimes', 'string', 'max:100'],
            'filters.disease' => ['sometimes', 'string', 'max:50'],
            'filters.indicators' => ['sometimes', 'array'],
            'filters.indicators.*' => ['string', 'max:100'],
        ])->validate();
        $unknown = array_diff(array_keys($filters), ['period', 'geography', 'domain', 'disease', 'indicators']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['filters' => 'Unsupported explorer filter: '.reset($unknown)]);
        }

        return ['name' => $validated['name'], 'filters' => $validated['filters'] ?? []];
    }

    private function authorize(User $user): void
    {
        if ($user->country_code !== config('health_financing.instance.country_code')) {
            throw new AuthorizationException('You cannot save explorer queries for this country.');
        }
        Gate::forUser($user)->authorize('save:indicator-explorer-queries');
    }

    private function owned(User $user, int $queryId): SavedIndicatorExplorerQuery
    {
        return SavedIndicatorExplorerQuery::query()->where('user_id', $user->id)->findOrFail($queryId);
    }
}
