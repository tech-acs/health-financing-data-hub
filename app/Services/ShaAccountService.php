<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\ExpenditureType;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaAdjustmentStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaQualitySeverity;
use App\Enums\ShaReconciliationStatus;
use App\Enums\ShaValueType;
use App\Models\AccountingRound;
use App\Models\AccountingRoundInput;
use App\Models\ApprovalWork;
use App\Models\CanonicalShaFact;
use App\Models\ExchangeDataset;
use App\Models\IchaClassification;
use App\Models\ShaAccount;
use App\Models\ShaAccountQualityFinding;
use App\Models\ShaAccountRow;
use App\Models\ShaBalancingAdjustment;
use App\Models\ShaReconciliationCheck;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\DatasetDependencyService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ShaAccountService
{
    public function __construct(private readonly ApprovalService $approvalService, private readonly ShaReconciliationService $reconciliationService, private readonly ExchangeDatasetService $exchange, private readonly DatasetDependencyService $dependencies, private readonly SourceAuthorizationGrantService $grants, private readonly NhaRevenueService $revenues) {}

    public function viewAccount(User $actor, ShaAccount $account): ShaAccount
    {
        Gate::forUser($actor)->authorize('viewAny', ShaAccount::class);
        abort_unless($account->country_code === $actor->country_code, 403);
        abort_unless($this->canDisclose($account), 403, 'Account source authorization is no longer valid.');
        foreach ($account->getAttribute('source_lineage') ?? [] as $lineage) {
            if (isset($lineage['exchange_version_id'])) {
                $this->exchange->detail($actor, ExchangeDataset::query()->findOrFail($lineage['exchange_version_id']));
            } elseif (isset($lineage['staged_source_id'], $lineage['source_row_id'])) {
                $source = StagedSource::query()->where('staged_source_id', $lineage['staged_source_id'])->firstOrFail();
                $row = SourceRow::query()->where('source_row_id', $lineage['source_row_id'])->firstOrFail();
                $this->grants->authorize($actor, [...$row->only(['concept', 'period', 'geography']),
                    'grant_id' => $source->source_authorization_grant_id, 'operation' => 'access']);
            }
        }

        return $account;
    }

    public function canViewAccount(User $actor, ShaAccount $account): bool
    {
        try {
            $this->viewAccount($actor, $account);

            return true;
        } catch (AuthorizationException|HttpException|ModelNotFoundException) {
            return false;
        }
    }

    public function canDisclose(ShaAccount $account, string $operation = 'reuse'): bool
    {
        if ($account->country_code !== config('health_financing.instance.country_code')) {
            return false;
        }
        foreach ($account->getAttribute('source_lineage') ?? [] as $lineage) {
            if (! is_array($lineage)) {
                return false;
            }
            if (isset($lineage['exchange_version_id'])) {
                $dataset = ExchangeDataset::query()->where('country_code', $account->country_code)->find($lineage['exchange_version_id']);
                $conditions = $dataset?->metadata['access_conditions'] ?? null;
                if (! is_array($conditions) || collect($conditions)->contains(
                    fn ($condition): bool => ! is_array($condition) || ! isset($condition['grant_id'])
                        || ! $this->grants->permitsUse((int) $condition['grant_id'], $condition['scope'] ?? [], $operation)
                )) {
                    return false;
                }
            } elseif (isset($lineage['staged_source_id'])) {
                $source = StagedSource::query()->where('country_code', $account->country_code)
                    ->where('staged_source_id', $lineage['staged_source_id'])->first();
                $row = SourceRow::query()->where('country_code', $account->country_code)
                    ->where('source_row_id', $lineage['source_row_id'] ?? null)->first();
                $scope = $row?->only(['concept', 'period', 'geography']) ?? [];
                if ($source === null || $row === null || $row->staged_source_id !== $source->id
                    || ! $this->grants->permitsUse((int) $source->source_authorization_grant_id,
                        $scope, $operation === 'reuse' ? 'transformation' : $operation)
                    || ($operation === 'reuse' && ($this->grants->isUseWithdrawn((int) $source->source_authorization_grant_id, $scope, 'reuse')
                        || $this->grants->isUseWithdrawn((int) $source->source_authorization_grant_id, $scope, 'access')))) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array<int, array{name: string, type: string, meaning: string}> */
    public function exchangeRequirements(): array
    {
        return [
            ['name' => 'period', 'type' => 'string', 'meaning' => 'reporting period'],
            ['name' => 'geography', 'type' => 'string', 'meaning' => 'reporting geography'],
            ['name' => 'expenditure_type', 'type' => 'string', 'meaning' => 'SHA expenditure type'],
            ['name' => 'value', 'type' => 'decimal', 'meaning' => 'health expenditure amount'],
            ['name' => 'HC', 'type' => 'string', 'meaning' => 'SHA 2011 health care function'],
            ['name' => 'HC_version', 'type' => 'string', 'meaning' => 'SHA classification version'],
        ];
    }

    /** @return Collection<int, ExchangeDataset> */
    public function compatibleExchangeInputs(User $actor): Collection
    {
        return $this->exchange->catalogue($actor)->filter(fn (ExchangeDataset $dataset): bool => $this->isCompatible($dataset))->values();
    }

    private function isCompatible(ExchangeDataset $dataset): bool
    {
        foreach ($this->exchangeRequirements() as $required) {
            $field = collect($dataset->metadata['fields'] ?? [])->firstWhere('name', $required['name']);
            if (! is_array($field) || ($field['type'] ?? null) !== $required['type'] || ($field['meaning'] ?? null) !== $required['meaning']) {
                return false;
            }
        }

        return ($dataset->metadata['quality']['status'] ?? null) === 'PASSED'
            && ($dataset->metadata['data_type'] ?? 'OBSERVED') === 'OBSERVED';
    }

    /** @param array<string, mixed> $attributes */
    public function assembleFromExchange(User $analyst, array $attributes): ShaAccount
    {
        Gate::forUser($analyst)->authorize('create', ShaAccount::class);
        $validated = validator($attributes, [
            'accounting_round_id' => ['required', 'integer'],
            'exchange_dataset_id' => ['required_without_all:inputs,revenue_inputs', 'integer'],
            'inputs' => ['required_without_all:exchange_dataset_id,revenue_inputs', 'array', 'min:1'],
            'inputs.*.exchange_dataset_id' => ['required', 'integer', 'distinct'],
            'inputs.*.role' => ['required', 'string', 'min:2', 'max:100'],
            'inputs.*.coverage' => ['required', 'string', 'min:2', 'max:200'],
            'inputs.*.reason' => ['required', 'string', 'min:10', 'max:2000'],
            'revenue_inputs' => ['sometimes', 'array', 'min:1'],
            'revenue_inputs.*.exchange_dataset_id' => ['required', 'integer', 'distinct'],
            'revenue_inputs.*.coverage' => ['required', 'string', 'min:2', 'max:200'],
            'revenue_inputs.*.reason' => ['required', 'string', 'min:10', 'max:2000'],
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'version' => ['required', 'string', 'max:50'],
            'source_selection_reason' => ['required_with:exchange_dataset_id', 'string', 'min:10', 'max:2000'],
            'expected_total' => ['nullable', 'numeric'],
            'allocations' => ['sometimes', 'array'],
            'allocations.*.row' => ['required', 'integer', 'min:1', 'distinct'],
            'allocations.*.reason' => ['required', 'string', 'min:10', 'max:2000'],
            'allocations.*.splits' => ['required', 'array', 'min:2'],
            'allocations.*.splits.*.code' => ['required', 'string'],
            'allocations.*.splits.*.ratio' => ['required', 'numeric', 'gt:0', 'lte:1'],
            'evidence_decisions' => ['sometimes', 'array'],
            'evidence_decisions.*.candidates' => ['required', 'array', 'min:2'],
            'evidence_decisions.*.candidates.*' => ['required', 'string', 'distinct'],
            'evidence_decisions.*.weights' => ['required', 'array'],
            'evidence_decisions.*.reason' => ['required', 'string', 'min:10', 'max:2000'],
        ])->validate();
        $round = AccountingRound::query()->where('country_code', $analyst->country_code)->with(['periods', 'classifications.codes'])->findOrFail($validated['accounting_round_id']);
        if ($round->getRawOriginal('status') !== 'OPEN' || ! $round->periods->contains('label', $validated['period'])) {
            throw ValidationException::withMessages(['accounting_round_id' => 'Choose an open round that declares this reporting period.']);
        }
        $selections = $validated['inputs'] ?? (isset($validated['exchange_dataset_id']) ? [[
            'exchange_dataset_id' => $validated['exchange_dataset_id'],
            'role' => 'Primary expenditure evidence', 'coverage' => $validated['period'].' / '.$validated['geography'],
            'reason' => $validated['source_selection_reason'],
        ]] : []);
        $datasets = collect();
        $records = collect();
        $currency = $round->reporting_currency;
        $basis = null;
        $dataType = null;
        foreach ($selections as $selection) {
            $dataset = $this->exchange->processingInput($analyst, $selection['exchange_dataset_id']);
            if (! $this->isCompatible($dataset)) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} is not eligible: check quality, observed data type and required SHA field meanings."]);
            }
            $this->authorizeEvidenceScope($analyst, $dataset, $validated['period'], $validated['geography']);
            $amountField = collect($dataset->metadata['fields'])->firstWhere('name', 'value');
            if (($amountField['currency'] ?? null) !== $currency) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} currency differs from the accounting round ({$currency}). Prepare a compatible version in Data Processing."]);
            }
            $inputBasis = $dataset->metadata['accounting_basis'] ?? null;
            if ($datasets->isNotEmpty() && $inputBasis !== $basis) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} has a different accounting basis. Harmonize the inputs before assembly."]);
            }
            $basis = $inputBasis;
            $inputType = $dataset->metadata['data_type'] ?? 'OBSERVED';
            if ($datasets->isNotEmpty() && $inputType !== $dataType) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} has a different data type. Do not mix actuals, budgets or estimates in an expenditure account."]);
            }
            $dataType = $inputType;
            $providerField = collect($dataset->metadata['fields'] ?? [])->firstWhere('name', 'HP');
            $providerVersionField = collect($dataset->metadata['fields'] ?? [])->firstWhere('name', 'HP_version');
            $providerFieldsVerified = is_array($providerField) && ($providerField['type'] ?? null) === 'string'
                && ($providerField['meaning'] ?? null) === 'SHA 2011 health care provider'
                && is_array($providerVersionField) && ($providerVersionField['type'] ?? null) === 'string'
                && ($providerVersionField['meaning'] ?? null) === 'SHA classification version';
            $scoped = collect($dataset->records)->filter(fn (array $record): bool => ($record['data']['period'] ?? null) === $validated['period']
                && ($record['data']['geography'] ?? null) === $validated['geography']);
            if ($scoped->isEmpty()) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} has no records for {$validated['period']} / {$validated['geography']}."]);
            }
            foreach ($scoped as $index => $record) {
                $data = $record['data'] ?? [];
                $boundary = $dataset->metadata['expenditure_type'] ?? null;
                if ($boundary !== null && ($data['expenditure_type'] ?? null) !== $boundary) {
                    throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} row ".($index + 1).' crosses its declared current/capital boundary.']);
                }
                $records->put(count($selections) === 1 ? $index : $records->count(),
                    [...$record, 'input_dataset_id' => $dataset->id, 'input_row' => $index + 1, 'provider_fields_verified' => $providerFieldsVerified]);
            }
            $datasets->push(['dataset' => $dataset, 'selection' => $selection]);
        }
        foreach ($records as $record) {
            $data = $record['data'] ?? [];
            if (! is_array($data) || ! $this->validEvidenceRow($data, $validated['period'], $validated['geography'])) {
                throw ValidationException::withMessages(['exchange_dataset_id' => 'Every input row must match the account scope and declare a valid expenditure type, amount and HC code.']);
            }
        }
        foreach (['HC', 'HF'] as $dimension) {
            $codes = $records->filter(fn (array $record): bool => ($record['data']['expenditure_type'] ?? null) === 'CURRENT')
                ->pluck('data.'.$dimension)->filter()->unique()->values();
            foreach ($codes as $code) {
                if ($datasets->count() === 1 && $codes->contains(fn (string $other): bool => $other !== $code && str_starts_with($other, $code.'.'))) {
                    throw ValidationException::withMessages(['exchange_dataset_id' => "The selected {$dimension} codes include a parent and child that could double count the same expenditure."]);
                }
            }
        }
        $conflicts = $this->evidenceConflicts($records, $datasets);
        [$weights, $resolved] = $this->resolveEvidenceDecisions($conflicts, $validated['evidence_decisions'] ?? []);
        $records = $records->filter(fn (array $record): bool => ! isset($weights[$record['input_dataset_id'].':'.$record['input_row']])
            || BigDecimal::of($weights[$record['input_dataset_id'].':'.$record['input_row']])->isGreaterThan(BigDecimal::zero()));
        foreach (['HC', 'HF'] as $dimension) {
            $codes = $records->pluck('data.'.$dimension)->filter()->unique();
            foreach ($codes as $code) {
                if ($codes->contains(fn (string $other): bool => $other !== $code && str_starts_with($other, $code.'.'))) {
                    throw ValidationException::withMessages(['evidence_decisions' => "The resolved {$dimension} codes include a parent and child that could double count expenditure."]);
                }
            }
        }
        $allocations = collect($validated['allocations'] ?? [])->keyBy('row');
        foreach ($allocations as $rowNumber => $allocation) {
            if (! $records->has($rowNumber - 1)) {
                throw ValidationException::withMessages(['allocations' => 'Each allocation must refer to a row in the selected account scope.']);
            }
            if (count(array_unique(array_column($allocation['splits'], 'code'))) !== count($allocation['splits'])) {
                throw ValidationException::withMessages(['allocations' => 'Each allocation must use distinct target codes.']);
            }
            $sum = BigDecimal::zero();
            foreach ($allocation['splits'] as $split) {
                $sum = $sum->plus((string) $split['ratio']);
            }
            if (! $sum->isEqualTo(BigDecimal::one())) {
                throw ValidationException::withMessages(['allocations' => 'Allocation proportions must sum to one.']);
            }
        }

        if ($datasets->count() > 1 && $allocations->isNotEmpty()) {
            throw ValidationException::withMessages(['allocations' => 'Proportional allocation with multiple inputs is not yet supported. Prepare allocated input versions first.']);
        }

        $revenue = isset($validated['revenue_inputs'])
            ? $this->revenues->select($analyst, $round, $validated['period'], $validated['geography'], $validated['revenue_inputs'])
            : null;
        if ($revenue !== null && collect($revenue['inputs'])->pluck('exchange_version_id')->intersect($datasets->pluck('dataset.id'))->isNotEmpty()) {
            throw ValidationException::withMessages(['revenue_inputs' => 'The same version cannot be both revenue and expenditure evidence.']);
        }

        return DB::transaction(function () use ($analyst, $validated, $round, $datasets, $records, $currency, $allocations, $weights, $resolved, $revenue): ShaAccount {
            $account = ShaAccount::create([
                'account_id' => (string) Str::uuid(), 'country_code' => $analyst->country_code,
                'accounting_round_id' => $round->id, 'period' => $validated['period'], 'geography' => $validated['geography'],
                'version' => $validated['version'], 'status' => ShaAccountStatus::Draft,
                'method_version' => $round->methodology_version, 'created_by_user_id' => $analyst->id,
                'is_partial' => false, 'revenue_evidence' => $revenue, 'source_lineage' => [...$datasets->map(fn (array $input): array => [
                    'exchange_version_id' => $input['dataset']->id, 'version_number' => $input['dataset']->version_number,
                    'dataset_key' => $input['dataset']->metadata['dataset_key'] ?? null,
                    'role' => $input['selection']['role'], 'coverage' => $input['selection']['coverage'],
                    'selection_reason' => $input['selection']['reason'],
                    'processing_provenance' => $input['dataset']->metadata['provenance'] ?? null,
                    'evidence_decisions' => collect($resolved)->filter(fn (array $decision): bool => $decision['candidates'][0]['exchange_version_id'] === $input['dataset']->id)
                        ->unique(fn (array $decision): string => implode(',', array_column($decision['candidates'], 'id')))->values()->all(),
                ])->all(), ...($revenue['inputs'] ?? [])],
                'mapping_lineage' => $datasets->count() === 1
                    ? ($datasets->first()['dataset']->metadata['provenance']['mappings'] ?? [])
                    : $datasets->map(fn (array $input): array => [
                        'exchange_version_id' => $input['dataset']->id, 'mappings' => $input['dataset']->metadata['provenance']['mappings'] ?? [],
                    ])->all(),
            ]);
            foreach ($records as $index => $record) {
                $data = $record['data'];
                $allocation = $allocations->get($index + 1);
                $splits = $allocation['splits'] ?? [['code' => $data['HC'], 'ratio' => '1']];
                $evidenceId = $record['input_dataset_id'].':'.$record['input_row'];
                $sourceValue = BigDecimal::of((string) $data['value'])->multipliedBy($weights[$evidenceId] ?? '1');
                $cumulativeRatio = BigDecimal::zero();
                $allocated = BigDecimal::zero();
                foreach ($splits as $split) {
                    $dimensions = ['HC' => $split['code']];
                    $versions = ['HC' => $data['HC_version']];
                    if (filled($data['HF'] ?? null)) {
                        $dimensions['HF'] = $data['HF'];
                        $versions['HF'] = $data['HF_version'];
                    }
                    $coordinates = $this->resolveCoordinates($round, $dimensions, $versions);
                    $providerIssue = null;
                    if (filled($data['HP'] ?? null) || filled($data['HP_version'] ?? null)) {
                        if (! $record['provider_fields_verified']) {
                            $providerIssue = 'The input does not declare HP and HP_version as string fields with meanings "SHA 2011 health care provider" and "SHA classification version", respectively.';
                        } else {
                            try {
                                $coordinates = $coordinates->concat($this->resolveCoordinates($round, ['HP' => $data['HP'] ?? null], ['HP' => $data['HP_version'] ?? null]));
                                if (blank($data['HP'] ?? null)) {
                                    $providerIssue = 'Provider code is missing.';
                                }
                            } catch (ValidationException $exception) {
                                $providerIssue = collect($exception->errors())->flatten()->first();
                            }
                        }
                    }
                    $cumulativeRatio = $cumulativeRatio->plus((string) $split['ratio']);
                    $cumulativeValue = $sourceValue->multipliedBy($cumulativeRatio)->toScale(8, RoundingMode::HalfUp);
                    $value = $cumulativeValue->minus($allocated);
                    $allocated = $cumulativeValue;
                    $lineage = ['exchange_version_id' => $record['input_dataset_id'], 'row' => $record['input_row'], 'upstream' => $record['lineage'] ?? [], ...($providerIssue === null ? [] : ['provider_issue' => ['code' => $data['HP'] ?? null, 'version' => $data['HP_version'] ?? null, 'reason' => $providerIssue]]), ...(! isset($resolved[$evidenceId]) ? [] : ['evidence_decision' => $resolved[$evidenceId]]), ...($allocation === null ? [] : ['allocation' => ['reason' => $allocation['reason'], 'ratio' => $split['ratio'], 'method' => 'proportional']])];
                    $row = ShaAccountRow::create([
                        'sha_account_id' => $account->id, 'expenditure_type' => $data['expenditure_type'],
                        'value' => (string) $value, 'unit' => $currency, 'value_type' => ShaValueType::tryFrom($data['value_type'] ?? 'REPORTED'),
                        'coverage_status' => $value->isZero() ? ShaCoverageStatus::Zero : ShaCoverageStatus::Complete,
                        'lineage' => $lineage,
                    ]);
                    $row->dimensions()->createMany($coordinates->map(fn (array $coordinate): array => [
                        'icha_classification_id' => $coordinate['classification']->id, 'icha_code_id' => $coordinate['code']->id,
                    ])->all());
                }
            }
            foreach ($datasets as $input) {
                $this->dependencies->record($analyst->country_code, 'exchange', $input['dataset']->id, 'sha_account', $account->id);
            }
            foreach ($revenue['inputs'] ?? [] as $input) {
                $this->dependencies->record($analyst->country_code, 'exchange', $input['exchange_version_id'], 'sha_account', $account->id);
            }
            $this->reconciliationService->run($account);
            $this->reconcile($account, isset($validated['expected_total']) ? (float) $validated['expected_total'] : null);

            return $account->load(['rows.dimensions.classification', 'rows.dimensions.code', 'reconciliationChecks']);
        });
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $conflicts
     * @param  array<int, array<string, mixed>>  $submitted
     * @return array{array<string, string>, array<string, array<string, mixed>>}
     */
    private function resolveEvidenceDecisions(array $conflicts, array $submitted): array
    {
        $decisions = collect($submitted);
        $weights = [];
        $resolved = [];
        foreach ($conflicts as $conflict) {
            $candidateIds = array_column($conflict, 'id');
            $decision = $decisions->first(fn (array $item): bool => count($item['candidates'] ?? []) === count($candidateIds)
                && array_diff($item['candidates'], $candidateIds) === [] && array_diff($candidateIds, $item['candidates']) === []);
            if ($decision === null || count(array_unique($decision['candidates'])) !== count($candidateIds)
                || ! is_array($decision['weights'] ?? null)
                || array_diff(array_keys($decision['weights']), $candidateIds) !== []
                || mb_strlen(trim((string) ($decision['reason'] ?? ''))) < 10) {
                throw ValidationException::withMessages(['evidence_decisions' => 'Every overlap needs an explicit decision naming all participating versions and rows and a rationale.']);
            }
            $sum = BigDecimal::zero();
            foreach ($candidateIds as $id) {
                $ratio = $decision['weights'][$id] ?? null;
                if (! is_scalar($ratio) || ! preg_match('/^(?:0(?:\.\d{1,8})?|1(?:\.0{1,8})?)$/', (string) $ratio)) {
                    throw ValidationException::withMessages(['evidence_decisions' => 'Every candidate needs a weight between zero and one.']);
                }
                $sum = $sum->plus((string) $ratio);
                $weights[$id] = (string) $ratio;
                $resolved[$id] = ['reason' => $decision['reason'], 'candidates' => $conflict,
                    'weights' => $decision['weights'], 'method' => count(array_filter($decision['weights'], fn ($weight): bool => BigDecimal::of((string) $weight)->isGreaterThan(BigDecimal::zero()))) === 1 ? 'source_of_record' : 'weighted_allocation'];
            }
            $selected = array_values(array_filter($conflict, fn (array $candidate): bool => BigDecimal::of($weights[$candidate['id']])->isGreaterThan(BigDecimal::zero())));
            $disjointSelection = count($selected) > 1 && collect($selected)->every(fn (array $candidate): bool => BigDecimal::of($weights[$candidate['id']])->isEqualTo(BigDecimal::one()));
            foreach ($selected as $index => $candidate) {
                foreach (array_slice($selected, 0, $index) as $prior) {
                    if ($this->overlappingCoordinates($candidate['HC'], $prior['HC'])
                        || ($candidate['exchange_version_id'] !== $prior['exchange_version_id'] && $candidate['coverage'] === $prior['coverage'])) {
                        $disjointSelection = false;
                    }
                }
            }
            if (! $sum->isEqualTo(BigDecimal::one()) && ! $disjointSelection) {
                throw ValidationException::withMessages(['evidence_decisions' => 'Competing evidence weights must sum to one.']);
            }
            if ($disjointSelection && ! $sum->isEqualTo(BigDecimal::one())) {
                foreach ($candidateIds as $id) {
                    $resolved[$id]['method'] = 'disaggregated_selection';
                }
            }
        }
        if ($decisions->count() !== count($conflicts)) {
            throw ValidationException::withMessages(['evidence_decisions' => 'Decisions must match current overlapping evidence exactly.']);
        }

        return [$weights, $resolved];
    }

    private function overlappingCoordinates(mixed $left, mixed $right): bool
    {
        return is_string($left) && is_string($right)
            && ($left === $right || str_starts_with($left, $right.'.') || str_starts_with($right, $left.'.'));
    }

    /** @param array<string, mixed> $data */
    private function validEvidenceRow(array $data, string $period, string $geography): bool
    {
        return ($data['period'] ?? null) === $period && ($data['geography'] ?? null) === $geography
            && in_array($data['expenditure_type'] ?? null, ['CURRENT', 'CAPITAL'], true)
            && is_numeric($data['value'] ?? null) && ! BigDecimal::of((string) $data['value'])->isNegative()
            && filled($data['HC'] ?? null) && filled($data['HC_version'] ?? null)
            && (filled($data['HF'] ?? null) === filled($data['HF_version'] ?? null))
            && ShaValueType::tryFrom((string) ($data['value_type'] ?? 'REPORTED')) !== null
            && ($data['value_type'] ?? 'REPORTED') !== ShaValueType::Modeled->value;
    }

    private function authorizeEvidenceScope(User $actor, ExchangeDataset $dataset, string $period, string $geography): void
    {
        foreach ($dataset->metadata['access_conditions'] ?? [] as $condition) {
            $scope = $condition['scope'] ?? [];
            if (! is_array($condition) || ! isset($condition['grant_id']) || ! is_array($scope)
                || ! isset($scope['concept'], $scope['period'], $scope['geography'])
                || ! in_array($scope['period'], [$period, '*'], true)
                || ! in_array($scope['geography'], [$geography, '*'], true)
                || ! $this->grants->permitsUse((int) $condition['grant_id'], [...$scope, 'period' => $period, 'geography' => $geography], 'reuse')) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} lacks current source-use permission for this account scope."]);
            }
            $this->grants->authorize($actor, ['grant_id' => $condition['grant_id'], 'concept' => $scope['concept'],
                'period' => $period, 'geography' => $geography, 'operation' => 'reuse']);
        }
    }

    /** @param Collection<int, array<string, mixed>> $records
     * @param  Collection<int, array<string, mixed>>  $datasets
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function evidenceConflicts(Collection $records, Collection $datasets): array
    {
        $items = $records->values()->all();
        $groups = [];
        foreach ($items as $index => $record) {
            foreach (array_slice($items, 0, $index, true) as $priorIndex => $prior) {
                if ($record['input_dataset_id'] === $prior['input_dataset_id']) {
                    continue;
                }
                $data = $record['data'];
                $other = $prior['data'];
                $sameCoverage = $datasets->first(fn (array $input): bool => $input['dataset']->id === $record['input_dataset_id'])['selection']['coverage']
                    === $datasets->first(fn (array $input): bool => $input['dataset']->id === $prior['input_dataset_id'])['selection']['coverage'];
                $sameLineage = ! empty($record['lineage']) && $record['lineage'] === ($prior['lineage'] ?? null);
                $sameExpenditure = ($data['expenditure_type'] ?? null) === ($other['expenditure_type'] ?? null);
                $overlappingHC = $this->overlappingCoordinates($data['HC'] ?? null, $other['HC'] ?? null);
                if ($sameCoverage && $sameExpenditure && ! $overlappingHC && ! $sameLineage) {
                    throw ValidationException::withMessages(['inputs' => 'Inputs declaring identical coverage must distinguish their populations before assembly.']);
                }
                if (($sameExpenditure && $overlappingHC)
                    || $sameLineage) {
                    $group = [$index => true, $priorIndex => true];
                    foreach ($groups as $key => $existing) {
                        if (array_intersect_key($existing, $group) !== []) {
                            $group += $existing;
                            unset($groups[$key]);
                        }
                    }
                    $groups[] = $group;
                }
            }
        }

        return array_values(array_map(fn (array $group): array => array_map(function (int $index) use ($items, $datasets): array {
            $record = $items[$index];

            $coverage = $datasets->first(fn (array $input): bool => $input['dataset']->id === $record['input_dataset_id'])['selection']['coverage'];

            return ['id' => $record['input_dataset_id'].':'.$record['input_row'], 'exchange_version_id' => $record['input_dataset_id'],
                'row' => $record['input_row'], 'period' => $record['data']['period'] ?? null, 'geography' => $record['data']['geography'] ?? null,
                'expenditure_type' => $record['data']['expenditure_type'] ?? null, 'HC' => $record['data']['HC'] ?? null, 'coverage' => $coverage,
                'amount' => (string) ($record['data']['value'] ?? '')];
        }, array_keys($group)), array_map(function (array $group): array {
            ksort($group);

            return $group;
        }, $groups)));
    }

    /** @param array<int, array<string, mixed>> $selections
     * @return array{conflicts: array<int, array<int, array<string, mixed>>>, total: ?string}
     */
    public function previewEvidence(User $analyst, array $selections, string $period, string $geography, string $currency, array $decisions = []): array
    {
        Gate::forUser($analyst)->authorize('create', ShaAccount::class);
        $datasets = collect();
        $records = collect();
        $seenDatasetIds = [];
        $basis = null;
        $dataType = null;
        foreach ($selections as $selection) {
            $dataset = $this->exchange->processingInput($analyst, (int) $selection['exchange_dataset_id']);
            if (isset($seenDatasetIds[$dataset->id])) {
                throw ValidationException::withMessages(['inputs' => 'Each selected input must be a distinct Exchange version.']);
            }
            $seenDatasetIds[$dataset->id] = true;
            $this->authorizeEvidenceScope($analyst, $dataset, $period, $geography);
            $before = $records->count();
            $amountField = collect($dataset->metadata['fields'] ?? [])->firstWhere('name', 'value');
            if (! $this->isCompatible($dataset) || ($amountField['currency'] ?? null) !== $currency
                || ($datasets->isNotEmpty() && ($dataset->metadata['accounting_basis'] ?? null) !== $basis)
                || ($datasets->isNotEmpty() && ($dataset->metadata['data_type'] ?? 'OBSERVED') !== $dataType)) {
                throw ValidationException::withMessages(['inputs' => 'The selected evidence is not compatible with this accounting round.']);
            }
            $basis = $dataset->metadata['accounting_basis'] ?? null;
            $dataType = $dataset->metadata['data_type'] ?? 'OBSERVED';
            $datasets->push(['dataset' => $dataset, 'selection' => $selection]);
            foreach ($dataset->records as $index => $record) {
                if (($record['data']['period'] ?? null) === $period && ($record['data']['geography'] ?? null) === $geography) {
                    $data = $record['data'];
                    if (! $this->validEvidenceRow($data, $period, $geography)
                        || (($dataset->metadata['expenditure_type'] ?? null) !== null && $data['expenditure_type'] !== $dataset->metadata['expenditure_type'])) {
                        throw ValidationException::withMessages(['inputs' => 'Selected evidence has an invalid expenditure row.']);
                    }
                    $records->push([...$record, 'input_dataset_id' => $dataset->id, 'input_row' => $index + 1]);
                }
            }
            if ($records->count() === $before) {
                throw ValidationException::withMessages(['inputs' => "Input #{$dataset->id} has no records for this account scope."]);
            }
        }
        $conflicts = $this->evidenceConflicts($records, $datasets);
        $weights = $decisions === [] && $conflicts !== [] ? [] : $this->resolveEvidenceDecisions($conflicts, $decisions)[0];
        if ($weights !== [] || $conflicts === []) {
            $selected = $records->filter(fn (array $record): bool => ! isset($weights[$record['input_dataset_id'].':'.$record['input_row']])
                || BigDecimal::of($weights[$record['input_dataset_id'].':'.$record['input_row']])->isGreaterThan(BigDecimal::zero()));
            foreach (['HC', 'HF'] as $dimension) {
                $codes = $selected->pluck('data.'.$dimension)->filter()->unique();
                foreach ($codes as $code) {
                    if ($codes->contains(fn (string $other): bool => $other !== $code && str_starts_with($other, $code.'.'))) {
                        throw ValidationException::withMessages(['evidence_decisions' => "The selected {$dimension} codes include overlapping parent and child values."]);
                    }
                }
            }
        }
        $conflicted = collect($conflicts)->flatten(1)->pluck('id')->all();
        $total = BigDecimal::zero();
        foreach ($records as $record) {
            $id = $record['input_dataset_id'].':'.$record['input_row'];
            if (! in_array($id, $conflicted, true)) {
                $total = $total->plus((string) $record['data']['value']);
            } else {
                if (isset($weights[$id])) {
                    $total = $total->plus(BigDecimal::of((string) $record['data']['value'])->multipliedBy($weights[$id]));
                }
            }
        }

        return ['conflicts' => $conflicts, 'total' => $weights === [] && $conflicts !== [] ? null : (string) $total->toScale((int) config('health_financing.display.currency_decimal_places', 2), RoundingMode::HalfUp)];
    }

    public function assemble(User $analyst, array $attributes): ShaAccount
    {
        $validated = validator($attributes, [
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'version' => ['required', 'string', 'max:50'],
            'is_partial' => ['nullable', 'boolean'],
            'partial_scope' => ['nullable', 'array'],
            'limitations' => ['nullable', 'string', 'max:5000'],
            'accounting_round_id' => ['required', 'integer'],
            'canonical_sha_fact_ids' => ['nullable', 'array', 'min:1'],
            'canonical_sha_fact_ids.*' => ['integer'],
        ])->validate();
        $round = null;
        $inputs = collect();
        $facts = collect();
        if ($validated['accounting_round_id'] ?? null) {
            $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->with(['periods', 'classifications.codes'])->findOrFail($validated['accounting_round_id']);
            $reportingPeriod = $round->periods->firstWhere('label', $validated['period']);
            if ($round->getRawOriginal('status') !== 'OPEN' || $reportingPeriod === null) {
                throw ValidationException::withMessages(['accounting_round_id' => 'The selected accounting round must be open and declare the selected period.']);
            }
            $periodStart = CarbonImmutable::parse($reportingPeriod->starts_on)->startOfDay();
            $periodEnd = CarbonImmutable::parse($reportingPeriod->ends_on)->endOfDay();
            $inputs = AccountingRoundInput::query()->with('fact.mappingRule')->where('accounting_round_id', $round->id)->get();
            $facts = isset($validated['canonical_sha_fact_ids'])
                ? CanonicalShaFact::query()
                    ->with('mappingRule')
                    ->where('country_code', config('health_financing.instance.country_code'))
                    ->where('period', $validated['period'])
                    ->where('geography', $validated['geography'])
                    ->whereIn('id', $validated['canonical_sha_fact_ids'])
                    ->whereHas('mappingRule', fn ($query) => $query->where('status', 'APPROVED')
                        ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $periodStart))
                        ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $periodEnd)))
                    ->get()
                : $inputs->pluck('fact')->filter(function (CanonicalShaFact $fact) use ($validated, $periodStart, $periodEnd): bool {
                    $mappingRule = $fact->mappingRule;
                    $effectiveFrom = $mappingRule?->getRawOriginal('effective_from');
                    $effectiveUntil = $mappingRule?->getRawOriginal('effective_until');

                    return $fact->period === $validated['period']
                        && $fact->geography === $validated['geography']
                        && $mappingRule instanceof SourceMappingRule
                        && $mappingRule->getRawOriginal('status') === 'APPROVED'
                        && ($effectiveFrom === null || CarbonImmutable::parse((string) $effectiveFrom)->lte($periodStart))
                        && ($effectiveUntil === null || CarbonImmutable::parse((string) $effectiveUntil)->gte($periodEnd));
                });
            if (isset($validated['canonical_sha_fact_ids']) && $facts->count() !== count(array_unique($validated['canonical_sha_fact_ids']))) {
                throw ValidationException::withMessages(['canonical_sha_fact_ids' => 'Every selected fact must belong to this deployment.']);
            }
            if (isset($validated['canonical_sha_fact_ids'])) {
                $inputs = collect();
            }
        }
        if ($facts->isEmpty()) {
            throw ValidationException::withMessages(['facts' => 'Approved canonical SHA facts are required before account assembly.']);
        }
        $sourceDecisions = $round instanceof AccountingRound
            ? $facts->mapWithKeys(fn (CanonicalShaFact $fact): array => [$fact->id => $this->sourceDecisionForFact($fact, $round)])
            : collect();

        $expectedTotal = isset($attributes['expected_total']) ? (float) $attributes['expected_total'] : null;

        return DB::transaction(function () use ($analyst, $validated, $facts, $inputs, $round, $sourceDecisions, $expectedTotal): ShaAccount {
            if ($round !== null && isset($validated['canonical_sha_fact_ids'])) {
                foreach ($facts as $fact) {
                    AccountingRoundInput::firstOrCreate([
                        'accounting_round_id' => $round->id,
                        'canonical_sha_fact_id' => $fact->id,
                    ], [
                        'source_decision_id' => $sourceDecisions->get($fact->id)?->id,
                        'selected_by_user_id' => $analyst->id,
                    ]);
                }
            }
            $account = ShaAccount::create([
                'account_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'accounting_round_id' => $round?->id,
                'period' => $validated['period'],
                'geography' => $validated['geography'],
                'version' => $validated['version'],
                'status' => ShaAccountStatus::Draft,
                'method_version' => 'sha-account-method-v1',
                'created_by_user_id' => $analyst->id,
                'is_partial' => (bool) ($validated['is_partial'] ?? false),
                'partial_scope' => $validated['partial_scope'] ?? null,
                'limitations' => $validated['limitations'] ?? null,
                'source_lineage' => $facts->pluck('lineage')->values()->all(),
                'mapping_lineage' => $facts->pluck('mapping_rule_id')->unique()->values()->all(),
            ]);
            foreach ($facts as $fact) {
                $factExpenditureType = ExpenditureType::tryFrom((string) $fact->getRawOriginal('expenditure_type'));
                if ($factExpenditureType === null) {
                    throw ValidationException::withMessages(['facts' => 'Every canonical SHA fact must declare CURRENT or CAPITAL expenditure type.']);
                }
                $dimensions = $fact->getAttribute('icha_dimensions');
                $dimensions = is_array($dimensions) ? $dimensions : [];
                $classificationVersions = $fact->getAttribute('icha_classification_versions');
                $classificationVersions = is_array($classificationVersions) ? $classificationVersions : [];
                $lineage = $fact->getAttribute('lineage');
                $lineage = is_array($lineage) ? $lineage : [];
                $value = $fact->value;
                $coverage = $lineage['coverage_status'] ?? ((float) $value === 0.0 ? ShaCoverageStatus::Zero->value : ShaCoverageStatus::Complete->value);
                $coordinates = $this->resolveCoordinates($round, $dimensions, $classificationVersions);
                $row = ShaAccountRow::create([
                    'sha_account_id' => $account->id,
                    'canonical_sha_fact_id' => $fact->id,
                    'source_decision_id' => $inputs->firstWhere('canonical_sha_fact_id', $fact->id)?->getAttribute('source_decision_id') ?? $sourceDecisions->get($fact->id)?->id,
                    'expenditure_type' => $factExpenditureType,
                    'value' => $value,
                    'unit' => $fact->unit,
                    'value_type' => $this->valueType($lineage),
                    'coverage_status' => ShaCoverageStatus::tryFrom((string) $coverage) ?? ShaCoverageStatus::Complete,
                    'lineage' => $lineage,
                ]);
                $row->dimensions()->createMany($coordinates->map(fn (array $coordinate): array => [
                    'icha_classification_id' => $coordinate['classification']->id,
                    'icha_code_id' => $coordinate['code']->id,
                ])->all());
            }
            $this->reconciliationService->run($account);
            $this->reconcile($account, $expectedTotal);

            return $account->load(['rows.dimensions.classification', 'rows.dimensions.code', 'reconciliationChecks']);
        });
    }

    private function sourceDecisionForFact(CanonicalShaFact $fact, AccountingRound $round): ?SourceDecision
    {
        $decisionId = data_get($fact->getAttribute('lineage'), 'source_decision_id');
        if (! is_string($decisionId) || $decisionId === '') {
            return null;
        }

        $decision = SourceDecision::query()
            ->where('decision_id', $decisionId)
            ->where('accounting_round_id', $round->id)
            ->where('status', 'APPROVED')
            ->first();
        if ($decision === null) {
            throw ValidationException::withMessages(['canonical_sha_fact_ids' => 'Every governed source decision must belong to the selected accounting round.']);
        }

        return $decision;
    }

    public function reconcile(ShaAccount $account, ?float $expectedValue = null): ShaReconciliationCheck
    {
        $reported = (float) $account->rows()->sum('value');
        $adjustments = (float) $account->balancingAdjustments()->where('status', ShaAdjustmentStatus::Approved->value)->sum('value');
        $expected = $expectedValue ?? $reported + $adjustments;
        $difference = $reported + $adjustments - $expected;
        $decisions = [];
        $lineage = $account->getAttribute('source_lineage');
        if (is_array($lineage)) {
            foreach ($lineage as $input) {
                foreach ($input['evidence_decisions'] ?? [] as $decision) {
                    $decisions[implode(',', array_column($decision['candidates'], 'id'))] = $decision;
                }
            }
        }

        return ShaReconciliationCheck::create([
            'sha_account_id' => $account->id,
            'check_type' => 'account_total_consistency',
            'expected_value' => $expected,
            'actual_value' => $reported + $adjustments,
            'difference' => $difference,
            'status' => abs($difference) < 0.00001 ? ShaReconciliationStatus::Pass : ShaReconciliationStatus::Fail,
            'details' => ['read_only' => true, 'adjustments_included' => $adjustments,
                'evidence_decisions' => array_values($decisions)],
        ]);
    }

    public function submitForReview(ShaAccount $account, User $analyst): ShaAccount
    {
        if ($account->getRawOriginal('status') !== ShaAccountStatus::Draft->value) {
            throw ValidationException::withMessages(['account' => 'Only draft accounts can be submitted for review.']);
        }
        $this->verifyExchangeAccess($account, $analyst);
        $findings = $this->runQualityChecks($account);
        if ($findings->where('severity', ShaQualitySeverity::Critical->value)->isNotEmpty()) {
            throw ValidationException::withMessages(['quality' => 'Critical quality findings must be resolved before review.']);
        }
        $work = ApprovalWork::create([
            'work_type' => 'review',
            'owner_id' => $account->created_by_user_id,
            'country_code' => $account->country_code,
            'subject_type' => $account->getMorphClass(),
            'subject_id' => $account->id,
            'action' => 'approve:review',
            'submitted_by_user_id' => $analyst->id,
        ]);
        $account->update(['status' => ShaAccountStatus::Review, 'approval_work_id' => $work->id, 'reviewer_user_id' => $analyst->id]);

        return $account->refresh();
    }

    public function approveAccount(ShaAccount $account, User $approver): ShaAccount
    {
        if ($account->getRawOriginal('status') !== ShaAccountStatus::Review->value || $account->approval_work_id === null) {
            throw ValidationException::withMessages(['account' => 'Only accounts under review can be approved.']);
        }
        $this->approvalService->check($approver, ['work_id' => $account->approval_work_id, 'action' => 'approve:review']);
        $this->verifyExchangeAccess($account, $approver);
        if ($account->qualityFindings()->where('severity', ShaQualitySeverity::Critical->value)->where('resolved', false)->exists()) {
            throw ValidationException::withMessages(['quality' => 'Critical quality findings block approval.']);
        }
        $account->update(['status' => ShaAccountStatus::Approved, 'approver_user_id' => $approver->id, 'decided_at' => now()]);
        $this->approvalService->complete($account->approvalWork, $approver, ApprovalWorkStatus::Approved);

        return $account->refresh();
    }

    public function rejectAccount(ShaAccount $account, User $approver, string $reason): ShaAccount
    {
        if ($account->getRawOriginal('status') !== ShaAccountStatus::Review->value || $account->approval_work_id === null) {
            throw ValidationException::withMessages(['account' => 'Only accounts under review can be rejected.']);
        }
        $this->approvalService->check($approver, ['work_id' => $account->approval_work_id, 'action' => 'approve:review']);
        $account->update(['status' => ShaAccountStatus::Rejected, 'approver_user_id' => $approver->id, 'rejection_reason' => $reason, 'decided_at' => now()]);
        $this->approvalService->complete($account->approvalWork, $approver, ApprovalWorkStatus::Rejected, $reason);

        return $account->refresh();
    }

    public function runQualityChecks(ShaAccount $account): Collection
    {
        $account->qualityFindings()->delete();
        $findings = collect();
        if ($account->rows()->count() === 0 && empty($account->revenue_evidence['rows'])) {
            $findings->push($this->finding($account, 'structure_missing_rows', ShaQualitySeverity::Critical, 'The account has no rows.'));
        } elseif ($account->rows()->count() === 0) {
            $findings->push($this->finding($account, 'revenue_only_no_che', ShaQualitySeverity::Warning, 'Revenue-only account: no expenditure evidence or CHE is available. Revenue must not be used to infer CHE.'));
        }
        foreach ($account->rows()->get() as $row) {
            $lineage = $row->getAttribute('lineage');
            $lineage = is_array($lineage) ? $lineage : [];
            $required = isset($lineage['exchange_version_id']) ? ['exchange_version_id', 'row'] : ['source_row_id', 'staged_source_id', 'source_checksum', 'mapping_rule_id', 'source_decision_id'];
            foreach ($required as $key) {
                if (! filled($lineage[$key] ?? null)) {
                    $findings->push($this->finding($account, 'lineage_missing_'.$key, ShaQualitySeverity::Critical, 'Row lineage is missing '.$key.'.'));
                }
            }
            if ($row->getRawOriginal('value_type') === ShaValueType::Unknown->value) {
                $findings->push($this->finding($account, 'unknown_value_type', ShaQualitySeverity::Warning, 'The account contains an unknown value type.'));
            }
        }
        if ($account->reconciliationChecks()->whereIn('status', ['FAIL'])->exists()) {
            $findings->push($this->finding($account, 'reconciliation_failed', ShaQualitySeverity::Critical, 'A reconciliation check has failed.'));
        }
        if ($account->balancingAdjustments()->where('status', ShaAdjustmentStatus::Pending->value)->exists()) {
            $findings->push($this->finding($account, 'adjustment_pending', ShaQualitySeverity::Critical, 'A balancing adjustment is pending approval.'));
        }

        return $findings;
    }

    public function verifyExchangeAccess(ShaAccount $account, User $actor): void
    {
        $lineage = $account->getAttribute('source_lineage');
        $creator = $account->creator;
        if (! is_array($lineage) || ! $creator instanceof User) {
            throw ValidationException::withMessages(['account' => 'The account input lineage or its owner is unavailable.']);
        }
        foreach ($lineage as $input) {
            if (is_array($input) && isset($input['exchange_version_id'])) {
                $this->exchange->processingInput($creator, (int) $input['exchange_version_id']);
                $this->exchange->inspectProcessingInput($actor, (int) $input['exchange_version_id']);
            }
        }
        if ($finding = $this->updatedExchangeInputFinding($account)) {
            throw ValidationException::withMessages(['account' => $finding]);
        }
    }

    public function updatedExchangeInputFinding(ShaAccount $account): ?string
    {
        foreach ($account->getAttribute('source_lineage') ?? [] as $source) {
            if (! isset($source['exchange_version_id'])) {
                continue;
            }
            $dataset = ExchangeDataset::query()->where('country_code', $account->country_code)->find($source['exchange_version_id']);
            if ($dataset?->exchange_dataset_edition_id !== null
                && ExchangeDataset::query()->where('exchange_dataset_edition_id', $dataset->exchange_dataset_edition_id)
                    ->where('version_number', '>', $dataset->version_number)->exists()) {
                return "Input #{$dataset->id} has a newer version. Review its impact and assemble a new account before approval; this historical result remains unchanged.";
            }
        }

        return null;
    }

    private function finding(ShaAccount $account, string $code, ShaQualitySeverity $severity, string $message): ShaAccountQualityFinding
    {
        return ShaAccountQualityFinding::create(['sha_account_id' => $account->id, 'code' => $code, 'severity' => $severity, 'message' => $message, 'scope' => ['period' => $account->period, 'geography' => $account->geography], 'details' => []]);
    }

    public function addAdjustment(ShaAccount $account, User $reviewer, array $attributes): ShaBalancingAdjustment
    {
        if ($account->reconciliationChecks()->latest('id')->first()?->getRawOriginal('status') !== ShaReconciliationStatus::Fail->value) {
            throw ValidationException::withMessages(['account' => 'Balancing adjustments are only available when the latest reconciliation check fails.']);
        }

        $validated = validator($attributes, [
            'value' => ['required', 'numeric'],
            'method' => ['required', 'string', 'max:255'],
            'assumptions' => ['required', 'string', 'max:5000'],
            'reliability' => ['required', 'string', 'max:100'],
        ])->validate();
        $adjustment = ShaBalancingAdjustment::create([
            ...$validated,
            'sha_account_id' => $account->id,
            'status' => ShaAdjustmentStatus::Pending,
            'reviewer_user_id' => $reviewer->id,
            'lineage' => ['account_id' => $account->account_id, 'version' => $account->version],
        ]);
        $work = ApprovalWork::create([
            'work_type' => 'review',
            'owner_id' => $account->created_by_user_id,
            'country_code' => $account->country_code,
            'subject_type' => $adjustment->getMorphClass(),
            'subject_id' => $adjustment->id,
            'action' => 'approve:review',
            'submitted_by_user_id' => $reviewer->id,
        ]);
        $adjustment->update(['approval_work_id' => $work->id]);

        return $adjustment->refresh();
    }

    public function approveAdjustment(ShaBalancingAdjustment $adjustment, User $approver): ShaBalancingAdjustment
    {
        if ($adjustment->getRawOriginal('status') !== ShaAdjustmentStatus::Pending->value || $adjustment->approval_work_id === null) {
            throw ValidationException::withMessages(['adjustment' => 'Only pending balancing adjustments can be approved.']);
        }
        app(ApprovalService::class)->check($approver, ['work_id' => $adjustment->approval_work_id, 'action' => 'approve:review']);
        $adjustment->update(['status' => ShaAdjustmentStatus::Approved, 'approver_user_id' => $approver->id, 'approved_at' => now()]);
        $this->approvalService->complete($adjustment->approvalWork, $approver, ApprovalWorkStatus::Approved);
        $lineage = $adjustment->getAttribute('lineage');
        $lineage = is_array($lineage) ? $lineage : [];
        ShaAccountRow::create([
            'sha_account_id' => $adjustment->sha_account_id,
            'canonical_sha_fact_id' => null,
            'sha_balancing_adjustment_id' => $adjustment->id,
            'expenditure_type' => 'CURRENT',
            'value' => $adjustment->value,
            'unit' => 'ETB',
            'value_type' => ShaValueType::Estimated,
            'coverage_status' => ShaCoverageStatus::Partial,
            'lineage' => $lineage + ['adjustment_id' => $adjustment->id, 'method' => $adjustment->method],
        ]);

        return $adjustment->refresh();
    }

    private function valueType(array $lineage): ShaValueType
    {
        return ShaValueType::tryFrom((string) ($lineage['value_type'] ?? '')) ?? ShaValueType::Reported;
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function resolveCoordinates(AccountingRound $round, array $dimensions, array $classificationVersions): Collection
    {
        $aliases = [
            'health_care_function' => 'HC',
            'health_care_provider' => 'HP',
            'health_financing_scheme' => 'HF',
            'financing_source' => 'FS',
        ];

        $coordinates = collect($dimensions)
            ->reject(fn (mixed $code, string $dimension): bool => $dimension === 'expenditure_type' || blank($code))
            ->mapWithKeys(fn (mixed $code, string $dimension): array => [$aliases[$dimension] ?? strtoupper($dimension) => $code]);

        return $coordinates->map(function (mixed $code, string $dimension) use ($round, $classificationVersions, $aliases): array {
            $sourceDimension = array_search($dimension, $aliases, true);
            $version = $classificationVersions[$dimension] ?? ($sourceDimension !== false ? ($classificationVersions[$sourceDimension] ?? null) : null);
            if (! is_string($version) || $version === '') {
                throw ValidationException::withMessages(['facts' => "The {$dimension} coordinate does not declare its target classification version."]);
            }
            $classification = $round->classifications->first(fn (IchaClassification $classification): bool => $classification->dimension === $dimension && $classification->version === $version);
            if (! $classification instanceof IchaClassification) {
                throw ValidationException::withMessages(['facts' => "The {$dimension} {$version} classification is not enabled for this accounting round."]);
            }
            $classificationCode = $classification->codes->firstWhere('code', (string) $code);
            if ($classificationCode === null || ! $classificationCode->is_selectable) {
                throw ValidationException::withMessages(['facts' => "The {$code} code is not valid for the round's {$classification->dimension} {$classification->version} classification."]);
            }
            $rawMaximumLevel = $classification->pivot->getAttribute('maximum_level');
            $maximumLevel = is_numeric($rawMaximumLevel) ? (int) $rawMaximumLevel : null;
            if ($maximumLevel !== null && $classificationCode->level > $maximumLevel) {
                throw ValidationException::withMessages(['facts' => "The {$code} code exceeds the round's level {$maximumLevel} depth for {$classification->dimension}."]);
            }

            return ['classification' => $classification, 'code' => $classificationCode];
        })->values();
    }
}
