<?php

namespace App\Livewire;

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

class SourceAuthorizationGrants extends Component
{
    public ?int $sourceOwnerId = null;

    public string $sourceName = '';

    public string $sourceFamily = '';

    public string $concepts = '';

    public string $periods = '';

    public string $geographies = '';

    public array $operations = [];

    public array $authorizedUserIds = [];

    public string $retentionTerms = '';

    public string $reuseTerms = '';

    public string $publicationTerms = '';

    public string $effectiveFrom = '';

    public ?string $effectiveUntil = null;

    public ?string $evidenceUri = null;

    public ?string $evidenceReference = null;

    public string $reason = '';

    public string $ownerType = 'MoH';

    public string $ownerName = '';

    public ?string $ownerContact = null;

    public ?string $ownerProvenanceUri = null;

    public ?string $ownerEvidenceReference = null;

    public array $supersedeReplacementIds = [];

    public array $supersedeReasons = [];

    public array $revocationReasons = [];

    public function boot(SourceAuthorizationGrantService $grantService): void
    {
        $this->grantService = $grantService;
    }

    public function mount(): void
    {
        $this->effectiveFrom = now()->toDateString();
        $this->operations = ['access', 'staging'];
    }

    public function createGrant(): void
    {
        $this->ensureAdministrator();

        $validated = Validator::make([
            'sourceOwnerId' => $this->sourceOwnerId,
            'sourceName' => $this->sourceName,
            'sourceFamily' => $this->sourceFamily,
            'concepts' => $this->normalizeList($this->concepts),
            'periods' => $this->normalizeList($this->periods),
            'geographies' => $this->normalizeList($this->geographies),
            'operations' => $this->operations,
            'authorizedUserIds' => $this->authorizedUserIds,
            'retentionTerms' => $this->retentionTerms,
            'reuseTerms' => $this->reuseTerms,
            'publicationTerms' => $this->publicationTerms,
            'effectiveFrom' => $this->effectiveFrom,
            'effectiveUntil' => $this->effectiveUntil,
            'evidenceUri' => $this->evidenceUri,
            'evidenceReference' => $this->evidenceReference,
            'reason' => $this->reason,
        ], [
            'sourceOwnerId' => ['required', Rule::exists('source_owners', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'sourceName' => ['required', 'string', 'max:255'],
            'sourceFamily' => ['required', 'string', 'max:100'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['string', 'max:255'],
            'periods' => ['required', 'array', 'min:1'],
            'periods.*' => ['string', 'max:50'],
            'geographies' => ['required', 'array', 'min:1'],
            'geographies.*' => ['string', 'max:100'],
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['string', Rule::in(config('health_financing.source_authorization.operations'))],
            'authorizedUserIds' => ['required', 'array', 'min:1'],
            'authorizedUserIds.*' => [Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'retentionTerms' => ['required', 'string', 'max:2000'],
            'reuseTerms' => ['required', 'string', 'max:2000'],
            'publicationTerms' => ['required', 'string', 'max:2000'],
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['nullable', 'date', 'after:effectiveFrom'],
            'evidenceUri' => ['nullable', 'url', 'max:2048'],
            'evidenceReference' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        $this->grantService->create(auth()->user(), [
            'source_owner_id' => $validated['sourceOwnerId'],
            'source_name' => $validated['sourceName'],
            'source_family' => $validated['sourceFamily'],
            'concepts' => $validated['concepts'],
            'periods' => $validated['periods'],
            'geographies' => $validated['geographies'],
            'operations' => $validated['operations'],
            'authorized_user_ids' => $validated['authorizedUserIds'],
            'retention_terms' => $validated['retentionTerms'],
            'reuse_terms' => $validated['reuseTerms'],
            'publication_terms' => $validated['publicationTerms'],
            'effective_from' => $validated['effectiveFrom'],
            'effective_until' => $validated['effectiveUntil'],
            'evidence_uri' => $validated['evidenceUri'],
            'evidence_reference' => $validated['evidenceReference'],
            'reason' => $validated['reason'],
        ]);

        $this->reset('sourceName', 'sourceFamily', 'concepts', 'periods', 'geographies', 'authorizedUserIds', 'retentionTerms', 'reuseTerms', 'publicationTerms', 'effectiveUntil', 'evidenceUri', 'evidenceReference', 'reason');
        $this->dispatch('grant-created');
    }

    public function createOwner(): void
    {
        $this->ensureAdministrator();

        $validated = Validator::make([
            'ownerType' => $this->ownerType,
            'ownerName' => $this->ownerName,
            'ownerContact' => $this->ownerContact,
            'ownerProvenanceUri' => $this->ownerProvenanceUri,
            'ownerEvidenceReference' => $this->ownerEvidenceReference,
        ], [
            'ownerType' => ['required', Rule::in(config('health_financing.source_authorization.owner_types'))],
            'ownerName' => ['required', 'string', 'max:255'],
            'ownerContact' => ['nullable', 'string', 'max:255'],
            'ownerProvenanceUri' => ['nullable', 'url', 'max:2048'],
            'ownerEvidenceReference' => ['nullable', 'string', 'max:255'],
        ])->validate();

        SourceOwner::create([
            'country_code' => config('health_financing.instance.country_code'),
            'owner_type' => $validated['ownerType'],
            'name' => $validated['ownerName'],
            'contact' => $validated['ownerContact'],
            'provenance_uri' => $validated['ownerProvenanceUri'],
            'evidence_reference' => $validated['ownerEvidenceReference'],
        ]);

        $this->reset('ownerName', 'ownerContact', 'ownerProvenanceUri', 'ownerEvidenceReference');
        $this->dispatch('owner-created');
    }

    public function submitForReview(int $grantId): void
    {
        $this->ensureAdministrator();
        $this->grantService->submitForReview($this->grant($grantId), auth()->user());
    }

    public function activateGrant(int $grantId): void
    {
        $this->ensureAdministrator();
        $this->grantService->activate($this->grant($grantId), auth()->user());
    }

    public function expireGrant(int $grantId): void
    {
        $this->ensureAdministrator();
        $this->grantService->expire($this->grant($grantId), auth()->user());
    }

    public function revokeGrant(int $grantId, ?string $reason = null): void
    {
        $this->ensureAdministrator();
        $reason ??= $this->revocationReasons[$grantId] ?? null;
        $reason = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']])->validate()['reason'];
        $this->grantService->revoke($this->grant($grantId), auth()->user(), $reason);
    }

    public function supersedeGrant(int $grantId, ?int $replacementId = null, ?string $reason = null): void
    {
        $this->ensureAdministrator();
        $replacementId ??= $this->supersedeReplacementIds[$grantId] ?? null;
        $reason ??= $this->supersedeReasons[$grantId] ?? null;
        $validated = Validator::make([
            'grantId' => $grantId,
            'replacementId' => $replacementId,
            'reason' => $reason,
        ], [
            'grantId' => ['required', 'integer'],
            'replacementId' => ['required', 'integer', Rule::exists('source_authorization_grants', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        $this->grantService->supersede($this->grant($grantId), $this->grant($validated['replacementId']), auth()->user(), $validated['reason']);
    }

    public function render(): View
    {
        abort_unless($this->isAdministrator(), 403);

        return view('livewire.source-authorization-grants', [
            'grants' => SourceAuthorizationGrant::query()->with('sourceOwner')->where('country_code', config('health_financing.instance.country_code'))->latest()->get(),
            'owners' => SourceOwner::query()->where('country_code', config('health_financing.instance.country_code'))->orderBy('name')->get(),
            'users' => User::query()->where('country_code', config('health_financing.instance.country_code'))->orderBy('name')->get(),
        ]);
    }

    private SourceAuthorizationGrantService $grantService;

    /**
     * @return array<int, string>
     */
    private function normalizeList(array|string $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value)));
        }

        return array_values(array_filter(preg_split('/[,\r\n]+/', $value) ?: []));
    }

    private function grant(int $grantId): SourceAuthorizationGrant
    {
        return SourceAuthorizationGrant::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($grantId);
    }

    private function ensureAdministrator(): void
    {
        abort_unless($this->isAdministrator(), 403);
    }

    private function isAdministrator(): bool
    {
        $user = auth()->user();

        return $user?->hasRole('instance-administrator') === true
            && $user->hasPermissionTo('manage source grants');
    }
}
