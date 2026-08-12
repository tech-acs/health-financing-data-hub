<?php

namespace App\Services;

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationGrantEvent;
use App\Models\SourceOwner;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SourceAuthorizationGrantService
{
    public const STATUS_DRAFT = 'DRAFT';

    public const STATUS_REVIEW = 'REVIEW';

    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const STATUS_REVOKED = 'REVOKED';

    public const STATUS_SUPERSEDED = 'SUPERSEDED';

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $administrator, array $attributes): SourceAuthorizationGrant
    {
        $this->ensureAdministrator($administrator);
        $owner = SourceOwner::findOrFail($attributes['source_owner_id']);
        abort_unless($owner->country_code === config('health_financing.instance.country_code'), 422);
        $authorizedUserIds = $attributes['authorized_user_ids'] ?? [];
        abort_unless(User::query()->whereIn('id', $authorizedUserIds)->where('country_code', config('health_financing.instance.country_code'))->count() === count($authorizedUserIds), 422);

        $grant = DB::transaction(function () use ($administrator, $attributes, $authorizedUserIds): SourceAuthorizationGrant {
            $grant = SourceAuthorizationGrant::create([
                ...$attributes,
                'country_code' => config('health_financing.instance.country_code'),
                'status' => self::STATUS_DRAFT,
                'created_by_user_id' => $administrator->id,
            ]);
            $grant->authorizedUsers()->sync($authorizedUserIds);
            $this->recordEvent($grant, $administrator, 'grant_created', null, self::STATUS_DRAFT, $attributes['reason'] ?? null);

            return $grant;
        });

        return $grant;
    }

    public function submitForReview(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        $this->ensureAdministrator($administrator);
        $this->ensureGrantScope($grant);
        $this->transition($grant, self::STATUS_DRAFT, self::STATUS_REVIEW, $administrator, 'submitted_for_review');

        return $grant->refresh();
    }

    public function activate(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        $this->ensureAdministrator($administrator);
        $this->ensureGrantScope($grant);
        DB::transaction(function () use ($grant, $administrator): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            abort_unless($grant->status === self::STATUS_REVIEW, 422, 'Only grants under review can be activated.');
            abort_unless(filled($grant->evidence_uri) || filled($grant->evidence_reference), 422, 'Source-owner evidence is required before activation.');
            $grant->update(['status' => self::STATUS_ACTIVE, 'activated_by_user_id' => $administrator->id]);
            $this->recordEvent($grant, $administrator, 'activated', self::STATUS_REVIEW, self::STATUS_ACTIVE, 'Grant activated after review.');
        });

        return $grant->refresh();
    }

    public function expire(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        $this->ensureAdministrator($administrator);
        $this->ensureGrantScope($grant);
        $this->transition($grant, self::STATUS_ACTIVE, self::STATUS_EXPIRED, $administrator, 'expired');

        return $grant->refresh();
    }

    public function revoke(SourceAuthorizationGrant $grant, User $administrator, string $reason): SourceAuthorizationGrant
    {
        $this->ensureAdministrator($administrator);
        $this->ensureGrantScope($grant);
        DB::transaction(function () use ($grant, $administrator, $reason): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            abort_unless(in_array($grant->status, [self::STATUS_REVIEW, self::STATUS_ACTIVE], true), 422, 'Only review or active grants can be revoked.');
            $fromStatus = $grant->status;
            $grant->update([
                'status' => self::STATUS_REVOKED,
                'revoked_by_user_id' => $administrator->id,
                'revocation_reason' => $reason,
            ]);
            $this->recordEvent($grant, $administrator, 'revoked', $fromStatus, self::STATUS_REVOKED, $reason);
        });

        return $grant->refresh();
    }

    public function supersede(SourceAuthorizationGrant $grant, SourceAuthorizationGrant $replacement, User $administrator, string $reason): SourceAuthorizationGrant
    {
        $this->ensureAdministrator($administrator);
        $this->ensureGrantScope($grant);
        $this->ensureGrantScope($replacement);
        DB::transaction(function () use ($grant, $replacement, $administrator, $reason): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $replacement = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($replacement->id);
            abort_unless($grant->id !== $replacement->id, 422, 'A grant cannot supersede itself.');
            abort_unless(in_array($grant->status, [self::STATUS_ACTIVE, self::STATUS_EXPIRED], true), 422, 'Only active or expired grants can be superseded.');
            abort_unless($replacement->country_code === config('health_financing.instance.country_code'), 403);
            abort_unless($replacement->status === self::STATUS_DRAFT, 422, 'The replacement grant must be a draft.');
            abort_unless($replacement->source_owner_id === $grant->source_owner_id, 422, 'The replacement grant must retain source ownership.');
            $fromStatus = $grant->status;
            $grant->update(['status' => self::STATUS_SUPERSEDED, 'superseded_by_id' => $replacement->id]);
            $this->recordEvent($grant, $administrator, 'superseded', $fromStatus, self::STATUS_SUPERSEDED, $reason, $replacement->id);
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
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
        $concept = $request['concept'];
        $period = $request['period'];
        $geography = $request['geography'];
        $operation = $request['operation'];
        $grant = SourceAuthorizationGrant::query()
            ->whereKey($request['grant_id'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', self::STATUS_ACTIVE)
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

    private function ensureAdministrator(User $administrator): void
    {
        abort_unless(
            $administrator->country_code === config('health_financing.instance.country_code')
                && $administrator->hasRole('instance-administrator')
                && $administrator->hasPermissionTo('manage source grants'),
            403,
        );
    }

    private function ensureGrantScope(SourceAuthorizationGrant $grant): void
    {
        abort_unless(
            $grant->country_code === config('health_financing.instance.country_code')
                && $grant->sourceOwner?->getAttribute('country_code') === config('health_financing.instance.country_code'),
            403,
        );
    }

    private function transition(SourceAuthorizationGrant $grant, string $fromStatus, string $toStatus, User $administrator, string $eventType): void
    {
        DB::transaction(function () use ($grant, $fromStatus, $toStatus, $administrator, $eventType): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            abort_unless($grant->status === $fromStatus, 422, 'The source authorization grant cannot make that transition.');
            $grant->update(['status' => $toStatus, 'reviewed_by_user_id' => $toStatus === self::STATUS_REVIEW ? $administrator->id : $grant->reviewed_by_user_id]);
            $this->recordEvent($grant, $administrator, $eventType, $fromStatus, $toStatus, null);
        });
    }

    private function recordEvent(
        SourceAuthorizationGrant $grant,
        User $administrator,
        string $eventType,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $reason,
        ?int $supersededById = null,
    ): void {
        SourceAuthorizationGrantEvent::create([
            'source_authorization_grant_id' => $grant->id,
            'source_owner_id' => $grant->source_owner_id,
            'actor_user_id' => $administrator->id,
            'country_code' => $grant->country_code,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'evidence_uri' => $grant->evidence_uri,
            'superseded_by_id' => $supersededById,
        ]);
    }
}
