<?php

namespace App\Services;

use App\Enums\SourceAuthorizationGrantEventType;
use App\Enums\SourceAuthorizationGrantStatus;
use App\Exceptions\SourceAuthorizationGrantTransitionException;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationGrantEvent;
use App\Models\SourceOwner;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SourceAuthorizationGrantService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $administrator, array $attributes): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('create', SourceAuthorizationGrant::class);
        $owner = SourceOwner::findOrFail($attributes['source_owner_id']);
        if ($owner->country_code !== config('health_financing.instance.country_code')) {
            throw ValidationException::withMessages(['source_owner_id' => 'The source owner must belong to Ethiopia.']);
        }
        $authorizedUserIds = $attributes['authorized_user_ids'] ?? [];
        if (User::query()->whereIn('id', $authorizedUserIds)->where('country_code', config('health_financing.instance.country_code'))->count() !== count($authorizedUserIds)) {
            throw ValidationException::withMessages(['authorized_user_ids' => 'Every authorized user must belong to Ethiopia.']);
        }

        $grant = DB::transaction(function () use ($administrator, $attributes, $authorizedUserIds): SourceAuthorizationGrant {
            $grant = SourceAuthorizationGrant::create([
                ...$attributes,
                'country_code' => config('health_financing.instance.country_code'),
                'status' => SourceAuthorizationGrantStatus::Draft,
                'created_by_user_id' => $administrator->id,
            ]);
            $grant->authorizedUsers()->sync($authorizedUserIds);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Created, null, SourceAuthorizationGrantStatus::Draft, $attributes['reason'] ?? null);

            return $grant;
        });

        return $grant;
    }

    public function submitForReview(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        $this->transition($grant, SourceAuthorizationGrantStatus::Draft, SourceAuthorizationGrantStatus::Review, $administrator, SourceAuthorizationGrantEventType::SubmittedForReview);

        return $grant->refresh();
    }

    public function activate(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        DB::transaction(function () use ($grant, $administrator): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $this->assertStatus($grant, SourceAuthorizationGrantStatus::Review);
            if (! filled($grant->evidence_uri) && ! filled($grant->evidence_reference)) {
                throw ValidationException::withMessages(['evidence' => 'Source-owner evidence is required before activation.']);
            }
            $grant->update(['status' => SourceAuthorizationGrantStatus::Active, 'activated_by_user_id' => $administrator->id]);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Activated, SourceAuthorizationGrantStatus::Review, SourceAuthorizationGrantStatus::Active, 'Grant activated after review.');
        });

        return $grant->refresh();
    }

    public function expire(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        $this->transition($grant, SourceAuthorizationGrantStatus::Active, SourceAuthorizationGrantStatus::Expired, $administrator, SourceAuthorizationGrantEventType::Expired);

        return $grant->refresh();
    }

    public function revoke(SourceAuthorizationGrant $grant, User $administrator, string $reason): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        DB::transaction(function () use ($grant, $administrator, $reason): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $fromStatus = $this->statusOf($grant);
            if (! in_array($fromStatus, [SourceAuthorizationGrantStatus::Review, SourceAuthorizationGrantStatus::Active], true)) {
                throw SourceAuthorizationGrantTransitionException::invalid($grant, [SourceAuthorizationGrantStatus::Review, SourceAuthorizationGrantStatus::Active], $fromStatus);
            }
            $grant->update([
                'status' => SourceAuthorizationGrantStatus::Revoked,
                'revoked_by_user_id' => $administrator->id,
                'revocation_reason' => $reason,
            ]);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Revoked, $fromStatus, SourceAuthorizationGrantStatus::Revoked, $reason);
        });

        return $grant->refresh();
    }

    public function supersede(SourceAuthorizationGrant $grant, SourceAuthorizationGrant $replacement, User $administrator, string $reason): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        Gate::forUser($administrator)->authorize('update', $replacement);
        DB::transaction(function () use ($grant, $replacement, $administrator, $reason): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $replacement = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($replacement->id);
            if ($grant->id === $replacement->id) {
                throw ValidationException::withMessages(['replacement_id' => 'A grant cannot supersede itself.']);
            }
            $fromStatus = $this->statusOf($grant);
            if (! in_array($fromStatus, [SourceAuthorizationGrantStatus::Active, SourceAuthorizationGrantStatus::Expired], true)) {
                throw SourceAuthorizationGrantTransitionException::invalid($grant, [SourceAuthorizationGrantStatus::Active, SourceAuthorizationGrantStatus::Expired], $fromStatus);
            }
            if ($this->statusOf($replacement) !== SourceAuthorizationGrantStatus::Draft) {
                throw SourceAuthorizationGrantTransitionException::invalid($replacement, SourceAuthorizationGrantStatus::Draft, $this->statusOf($replacement));
            }
            if ($replacement->source_owner_id !== $grant->source_owner_id) {
                throw ValidationException::withMessages(['replacement_id' => 'The replacement grant must retain source ownership.']);
            }
            $grant->update(['status' => SourceAuthorizationGrantStatus::Superseded, 'superseded_by_id' => $replacement->id]);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Superseded, $fromStatus, SourceAuthorizationGrantStatus::Superseded, $reason, $replacement->id);
        });

        return $grant->refresh();
    }

    /**
     * @param  array{grant_id: int, concept: string, period: string, geography: string, operation: string}  $request
     */
    public function authorize(User $actor, array $request): SourceAuthorizationGrant
    {
        $request = Validator::make($request, [
            'grant_id' => ['required', 'integer'],
            'concept' => ['required', 'string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'operation' => ['required', 'string', Rule::in(config('health_financing.source_authorization.operations'))],
        ])->validate();
        if ($actor->country_code !== config('health_financing.instance.country_code')) {
            throw new AuthorizationException('The actor is outside the Ethiopia scope.');
        }
        $concept = $request['concept'];
        $period = $request['period'];
        $geography = $request['geography'];
        $operation = $request['operation'];
        $grant = SourceAuthorizationGrant::query()
            ->whereKey($request['grant_id'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', SourceAuthorizationGrantStatus::Active->value)
            ->where('effective_from', '<=', now())
            ->where(function ($query) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->with('sourceOwner')
            ->first();

        $concepts = $grant?->getAttribute('concepts');
        $periods = $grant?->getAttribute('periods');
        $geographies = $grant?->getAttribute('geographies');
        $operations = $grant?->getAttribute('operations');

        if ($grant === null
            || $grant->sourceOwner?->getAttribute('country_code') !== config('health_financing.instance.country_code')
            || ! $grant->authorizedUsers()->whereKey($actor->id)->exists()
            || ! is_array($concepts) || ! in_array($concept, $concepts, true)
            || ! is_array($periods) || ! in_array($period, $periods, true)
            || ! is_array($geographies) || ! in_array($geography, $geographies, true)
            || ! is_array($operations) || ! in_array($operation, $operations, true)) {
            throw new AuthorizationException('No valid Ethiopia source authorization grant covers this request.');
        }

        return $grant;
    }

    /**
     * Authorization seam for issue #25: call this before creating a staged submission.
     *
     * @param  array{grant_id: int, concept: string, period: string, geography: string}  $request
     */
    public function authorizeForStaging(User $actor, array $request): SourceAuthorizationGrant
    {
        return $this->authorize($actor, [...$request, 'operation' => 'staging']);
    }

    /**
     * @param  array{grant_id: int, concept: string, period: string, geography: string}  $request
     */
    public function authorizeForReplay(User $actor, array $request): SourceAuthorizationGrant
    {
        return $this->authorize($actor, [...$request, 'operation' => 'replay']);
    }

    private function transition(SourceAuthorizationGrant $grant, SourceAuthorizationGrantStatus $fromStatus, SourceAuthorizationGrantStatus $toStatus, User $administrator, SourceAuthorizationGrantEventType $eventType): void
    {
        DB::transaction(function () use ($grant, $fromStatus, $toStatus, $administrator, $eventType): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $this->assertStatus($grant, $fromStatus);
            $grant->update(['status' => $toStatus, 'reviewed_by_user_id' => $toStatus === SourceAuthorizationGrantStatus::Review ? $administrator->id : $grant->reviewed_by_user_id]);
            $this->recordEvent($grant, $administrator, $eventType, $fromStatus, $toStatus, null);
        });
    }

    private function assertStatus(SourceAuthorizationGrant $grant, SourceAuthorizationGrantStatus $expectedStatus): void
    {
        $actualStatus = $this->statusOf($grant);

        if ($actualStatus !== $expectedStatus) {
            throw SourceAuthorizationGrantTransitionException::invalid($grant, $expectedStatus, $actualStatus);
        }
    }

    private function statusOf(SourceAuthorizationGrant $grant): SourceAuthorizationGrantStatus
    {
        return SourceAuthorizationGrantStatus::from((string) $grant->getRawOriginal('status'));
    }

    private function recordEvent(
        SourceAuthorizationGrant $grant,
        User $administrator,
        SourceAuthorizationGrantEventType $eventType,
        ?SourceAuthorizationGrantStatus $fromStatus,
        ?SourceAuthorizationGrantStatus $toStatus,
        ?string $reason,
        ?int $supersededById = null,
    ): void {
        SourceAuthorizationGrantEvent::create([
            'source_authorization_grant_id' => $grant->id,
            'source_owner_id' => $grant->source_owner_id,
            'actor_user_id' => $administrator->id,
            'country_code' => $grant->country_code,
            'event_type' => $eventType->value,
            'from_status' => $fromStatus?->value,
            'to_status' => $toStatus?->value,
            'reason' => $reason,
            'evidence_uri' => $grant->evidence_uri,
            'superseded_by_id' => $supersededById,
        ]);
    }
}
