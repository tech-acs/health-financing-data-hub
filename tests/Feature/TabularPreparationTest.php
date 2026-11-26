<?php

use App\Jobs\PrepareTabularDataset;
use App\Models\BuiltInPipelineRun;
use App\Models\ProcessingRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\TabularPreparationRevision;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\TabularPreparationService;
use App\Services\SourceAuthorizationGrantService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    config(['tabular' => require base_path('config/tabular.php')]);
});

test('concurrent managers allocate distinct immutable revisions on sqlite', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('This concurrency test requires pcntl.');
    }

    $path = tempnam(is_dir('/tmp/opencode') ? '/tmp/opencode' : sys_get_temp_dir(), 'tabular-concurrency-');
    $originalConnection = DB::getDefaultConnection();
    $children = [];

    try {
        config(['database.connections.tabular_concurrency' => [
            ...config('database.connections.sqlite'), 'database' => $path,
        ]]);
        DB::setDefaultConnection('tabular_concurrency');
        Artisan::call('migrate', ['--database' => 'tabular_concurrency', '--force' => true]);
        Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\TestSeeder', '--force' => true]);
        [$actor, $input, $revision] = tabularScenario();
        $settings = $revision->configuration;
        DB::disconnect('tabular_concurrency');

        for ($index = 0; $index < 2; $index++) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($sockets[0]);
                fread($sockets[1], 1);
                try {
                    DB::disconnect('tabular_concurrency');
                    $created = app(TabularPreparationService::class)->saveDraft($actor, $input->id, $settings);
                    $available = app(TabularPreparationService::class)->makeAvailable($actor, $created);
                    fwrite($sockets[1], json_encode(['id' => $available->id, 'status' => $available->status], JSON_THROW_ON_ERROR));
                } catch (Throwable $exception) {
                    fwrite($sockets[1], json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR));
                }
                fclose($sockets[1]);
                exit(0);
            }
            fclose($sockets[1]);
            $children[] = ['pid' => $pid, 'socket' => $sockets[0]];
        }

        foreach ($children as $child) {
            fwrite($child['socket'], '1');
        }
        $results = [];
        foreach ($children as $child) {
            $results[] = json_decode(stream_get_contents($child['socket']), true, flags: JSON_THROW_ON_ERROR);
            fclose($child['socket']);
            pcntl_waitpid($child['pid'], $status);
            expect(pcntl_wexitstatus($status))->toBe(0);
        }

        foreach ($results as $result) {
            if (isset($result['error'])) {
                throw new RuntimeException($result['error']);
            }
        }
        expect(array_column($results, 'status'))->toBe(['AVAILABLE', 'AVAILABLE'])
            ->and(array_unique(array_column($results, 'id')))->toHaveCount(2);
        foreach ($results as $result) {
            $saved = app(TabularPreparationService::class)->revision($actor, TabularPreparationRevision::findOrFail($result['id']));
            expect($saved->content_hash)->toBe(hash('sha256', json_encode($saved->configuration, JSON_THROW_ON_ERROR)))
                ->and($saved->configuration['fields'])->toBe($revision->configuration['fields'])
                ->and(fn () => $saved->update(['name' => 'Changed']))->toThrow(LogicException::class);
        }
        $draft = app(TabularPreparationService::class)->saveDraft($actor, $input->id, $settings);
        DB::disconnect('tabular_concurrency');
        $children = [];
        foreach (['edit', 'publish'] as $action) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($sockets[0]);
                fread($sockets[1], 1);
                fwrite($sockets[1], 'r');
                try {
                    DB::disconnect('tabular_concurrency');
                    $notified = false;
                    DB::connection('tabular_concurrency')->beforeExecuting(function (string $query) use (&$notified, $sockets): void {
                        if (! $notified && str_starts_with(strtolower($query), 'update "tabular_preparation_revisions"')) {
                            $notified = true;
                            fwrite($sockets[1], 'a');
                        }
                    });
                    $service = app(TabularPreparationService::class);
                    if ($action === 'edit') {
                        $service->saveDraft($actor, $input->id, [...$settings, 'name' => 'Edited safely'], $draft);
                    } else {
                        $service->makeAvailable($actor, $draft);
                    }
                    fwrite($sockets[1], 'success');
                } catch (ValidationException $exception) {
                    fwrite($sockets[1], 'rejected');
                } catch (Throwable $exception) {
                    fwrite($sockets[1], 'error: '.$exception->getMessage());
                }
                fclose($sockets[1]);
                exit(0);
            }
            fclose($sockets[1]);
            $children[$action] = ['pid' => $pid, 'socket' => $sockets[0]];
        }
        $blockingConnection = new PDO('sqlite:'.$path);
        $blockingConnection->exec('BEGIN IMMEDIATE');
        foreach ($children as $child) {
            fwrite($child['socket'], '1');
        }
        foreach ($children as $child) {
            expect(fread($child['socket'], 1))->toBe('r');
        }
        foreach ($children as $child) {
            stream_set_timeout($child['socket'], 5);
            expect(fread($child['socket'], 1))->toBe('a');
        }
        $read = array_column($children, 'socket');
        $write = null;
        $except = null;
        expect(stream_select($read, $write, $except, 0, 200000))->toBe(0);
        $blockingConnection->exec('COMMIT');
        $blockingConnection = null;
        $outcomes = [];
        foreach ($children as $action => $child) {
            $outcomes[$action] = stream_get_contents($child['socket']);
            fclose($child['socket']);
            pcntl_waitpid($child['pid'], $status);
            expect(pcntl_wexitstatus($status))->toBe(0);
        }
        $published = $draft->fresh();
        expect($outcomes['publish'])->toBe('success')
            ->and($outcomes['edit'])->toBeIn(['success', 'rejected'])
            ->and($published->status)->toBe('AVAILABLE')
            ->and($published->name)->toBe($outcomes['edit'] === 'success' ? 'Edited safely' : $draft->name)
            ->and($published->content_hash)->toBe(hash('sha256', json_encode($published->configuration, JSON_THROW_ON_ERROR)));
    } finally {
        DB::disconnect('tabular_concurrency');
        DB::setDefaultConnection($originalConnection);
        if (is_string($path)) {
            unlink($path);
        }
    }
});

test('a manager cannot use or overwrite a draft based on another users private input', function () {
    [$owner, $input, $available, $service] = tabularScenario();
    $draft = $service->saveDraft($owner, $input->id, $available->configuration);
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $otherInput = $input->replicate();
    $otherInput->collected_by_user_id = $manager->id;
    $otherInput->version_number = 2;
    $otherInput->save();

    expect(fn () => $service->preview($manager, $otherInput->id, $available))
        ->toThrow(HttpException::class)
        ->and(fn () => $service->saveDraft($manager, $otherInput->id, $draft->configuration, $draft))
        ->toThrow(HttpException::class);
    expect($draft->fresh()->reference_version_id)->toBe($input->id);
});

test('run history and admission do not disclose a private reference to another manager', function () {
    [$owner, $input, $revision, $service] = tabularScenario();
    $originalRun = $service->execute($owner, $input->id, $revision);
    $service->process($originalRun->id);
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $otherInput = $input->replicate();
    $otherInput->collected_by_user_id = $manager->id;
    $otherInput->version_number = 2;
    $otherInput->save();
    $run = $originalRun->fresh()->replicate();
    $run->warehouse_dataset_version_id = $otherInput->id;
    $run->executed_by_user_id = $manager->id;
    $run->save();

    expect(fn () => $service->view($manager, $run))->toThrow(HttpException::class)
        ->and(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($manager, $run))->toThrow(HttpException::class)
        ->and($service->runs($manager)->pluck('id')->all())->not->toContain($run->id);
});

test('managers see only safe metadata for governed runs without disclosure rights', function () {
    [$actor, $input, $revision, $service, $grant] = tabularScenario("id,name\n0007,Secret clinic\n", governed: true);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $manager = User::factory()->create();
    $manager->assignRole('administrator');

    $visible = $service->view($manager, $run);
    expect($visible->getAttribute('audit_redacted'))->toBeTrue()
        ->and($visible->getAttribute('configuration'))->toBeNull()
        ->and($visible->getAttribute('output'))->toBeNull()
        ->and($service->runs($manager)->pluck('id')->all())->toContain($run->id)
        ->and($service->runs($manager)->first()->getAttribute('output'))->toBeNull();

    $this->actingAs($manager);
    Livewire::test('pages::processing.tabular.show', ['run' => $run->id])
        ->assertSee('Metadata only')
        ->assertDontSee('Secret clinic')
        ->assertDontSee('Request warehouse admission');

    $grant->authorizedUsers()->attach($manager);
    expect($service->view($manager, $run)->output[0]['data']['label'])->toBe('Secret clinic');
    $grant->authorizedUsers()->detach($manager);
    expect($service->view($manager, $run)->getAttribute('audit_redacted'))->toBeTrue();
    $privateInput = $input->replicate();
    $privateInput->source_authorization_grant_id = null;
    $privateInput->version_number = 2;
    $privateInput->save();
    for ($index = 0; $index < 51; $index++) {
        $privateRun = $run->fresh()->replicate();
        $privateRun->warehouse_dataset_version_id = $privateInput->id;
        $privateRun->save();
    }
    expect($service->runs($manager)->pluck('id')->all())->toContain($run->id);
    $manager->update(['country_code' => 'KEN']);
    expect(fn () => $service->view($manager->fresh(), $run))->toThrow(HttpException::class);
});

test('a copied revision does not disclose an inaccessible private origin', function () {
    [$owner, $input, $origin, $service] = tabularScenario();
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $otherInput = $input->replicate();
    $otherInput->collected_by_user_id = $manager->id;
    $otherInput->version_number = 2;
    $otherInput->save();
    $copy = $origin->replicate();
    $settings = $origin->configuration;
    $settings['copied_from_revision_id'] = $origin->id;
    $copy->reference_version_id = $otherInput->id;
    $copy->configuration = $settings;
    $copy->content_hash = hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    $copy->save();

    expect(fn () => $service->revision($manager, $copy))->toThrow(HttpException::class)
        ->and(fn () => $service->preview($manager, $otherInput->id, $copy))->toThrow(HttpException::class);
});

test('admitted provenance retains the reference input access conditions', function () {
    [$actor, $baseline, $revision, $service, $grant] = tabularScenario(governed: true);
    $input = $baseline->replicate();
    $input->source_authorization_grant_id = null;
    $input->version_number = 2;
    $input->save();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $warehouse = app(ExchangeDatasetService::class);
    $dataset = $warehouse->admitBuiltIn($actor, $run);

    $grant->authorizedUsers()->detach($actor);
    expect(fn () => $warehouse->detail($actor, $dataset))->toThrow(HttpException::class);
});

test('retention review refuses to purge a reference used by a mixed-source run', function () {
    [$actor, $baseline, $revision, $service, $grant] = tabularScenario(governed: true);
    $input = $baseline->replicate();
    $input->source_authorization_grant_id = null;
    $input->version_number = 2;
    Storage::disk('local')->copy($baseline->file_path, 'warehouse/originals/independent-copy');
    $input->file_path = 'warehouse/originals/independent-copy';
    $input->save();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $authorization = app(SourceAuthorizationGrantService::class);
    expect($authorization->impact($actor, $grant)['built_in_run'])->toContain($run->id);
    $withdrawal = $authorization->withdraw($actor, $grant, [
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention'],
    ], 'Withdraw the retained source material.');

    expect(fn () => $authorization->reviewRetention($actor, $withdrawal, 'purge', 'Review the mixed source before disposal.'))
        ->toThrow(ValidationException::class)
        ->and($run->fresh()->status)->toBe('SUCCEEDED');
});

test('partial source descriptions are unverified rather than verified', function () {
    [$actor, $input, $original, $service] = tabularScenario();
    $partiallyDescribed = $input->replicate();
    $partiallyDescribed->version_number = 2;
    $partiallyDescribed->pipeline_manifest = [
        ...$input->pipeline_manifest,
        'field_descriptions' => [['name' => 'id', 'meaning' => 'Identifier']],
    ];
    $partiallyDescribed->save();
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $partiallyDescribed->id, $original->configuration));

    expect($service->preview($actor, $partiallyDescribed->id, $revision)['metadata_assurance'])->toBe('UNVERIFIED');
});

test('unsupported historical settings are blocked instead of reinterpreted', function (callable $alter) {
    [$actor, $input, $available, $service] = tabularScenario();
    $historical = $available->replicate();
    $settings = $available->configuration;
    $alter($settings);
    $historical->status = 'DRAFT';
    $historical->configuration = $settings;
    $historical->content_hash = hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    $historical->save();
    $service->makeAvailable($actor, $historical);

    expect(fn () => $service->preview($actor, $input->id, $historical->fresh()))
        ->toThrow(ValidationException::class);
})->with([
    'parser format' => [function (array &$settings): void {
        $settings['parser']['format'] = 'XLSX';
    }],
    'field type' => [function (array &$settings): void {
        $settings['fields'][1]['type'] = 'duration';
    }],
    'date format' => [function (array &$settings): void {
        $settings['fields'][1]['type'] = 'date';
        $settings['fields'][1]['date_format'] = 'Y-m-d H:i';
    }],
    'overlapping boolean tokens' => [function (array &$settings): void {
        $settings['fields'][1] = [...$settings['fields'][1], 'type' => 'boolean', 'true_tokens' => ['yes'],
            'false_tokens' => ['no'], 'missing_tokens' => ['yes']];
    }],
    'unrecognized rule' => [function (array &$settings): void {
        $settings['fields'][1]['convert_timezone'] = true;
    }],
    'unrecognized parser option' => [function (array &$settings): void {
        $settings['parser']['escape'] = '\\';
    }],
    'unrecognized preparation rule' => [function (array &$settings): void {
        $settings['filter'] = 'some expression';
    }],
]);

test('a changed field contract cannot enter another edition of the same target series', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $warehouse = app(ExchangeDatasetService::class);
    $previous = $warehouse->admitBuiltIn($actor, $run);
    $warehouse->selectCurrent($actor, $previous);

    $edition = $input->edition->replicate();
    $edition->coverage = '2027';
    $edition->save();
    $next = $input->replicate();
    $next->warehouse_dataset_edition_id = $edition->id;
    $next->save();
    $settings = $revision->configuration;
    $settings['fields'][1]['meaning'] = 'Different meaning';
    $nextRevision = $service->makeAvailable($actor, $service->saveDraft($actor, $next->id, $settings));
    $nextRun = $service->execute($actor, $next->id, $nextRevision);
    $service->process($nextRun->id);

    expect(fn () => $warehouse->admitBuiltIn($actor, $nextRun))->toThrow(ValidationException::class)
        ->and($warehouse->current($actor, $previous)?->id)->toBe($previous->id)
        ->and($warehouse->detail($actor, $previous)->records)->toBe($run->fresh()->output);

    $settings['compatibility_baseline_id'] = $previous->id;
    $settings['compatibility_reason'] = 'The revised label describes the same source field.';
    $settings['compatibility_acknowledged'] = true;
    $resolved = $service->makeAvailable($actor, $service->saveDraft($actor, $next->id, $settings));
    $resolvedRun = $service->execute($actor, $next->id, $resolved);
    $service->process($resolvedRun->id);
    $admitted = $warehouse->admitBuiltIn($actor, $resolvedRun);
    expect($admitted->metadata['fields'][1]['meaning'])->toBe('Different meaning')
        ->and($warehouse->current($actor, $previous)?->id)->toBe($previous->id)
        ->and($revision->fresh()->configuration['fields'][1]['meaning'])->toBe('Name');
});

test('a manager must be authorized to inspect a compatibility baseline', function () {
    [$owner, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($owner, $input->id, $revision);
    $service->process($run->id);
    $baseline = app(ExchangeDatasetService::class)->admitBuiltIn($owner, $run);
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $otherInput = $input->replicate();
    $otherInput->collected_by_user_id = $manager->id;
    $otherInput->version_number = 2;
    $otherInput->save();
    $settings = $revision->configuration;
    $settings['compatibility_baseline_id'] = $baseline->id;
    $settings['compatibility_reason'] = 'Reviewed.';
    $settings['compatibility_acknowledged'] = true;

    expect(fn () => $service->saveDraft($manager, $otherInput->id, $settings))->toThrow(HttpException::class);
});

test('a changed declared record grain requires an explicit compatibility decision', function () {
    [$actor, $input, $original, $service] = tabularScenario();
    $settings = $original->configuration;
    $settings['grain'] = 'One row per facility';
    $firstRevision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $run = $service->execute($actor, $input->id, $firstRevision);
    $service->process($run->id);
    $baseline = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    $settings['grain'] = 'One row per facility and month';
    $nextRevision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $nextRun = $service->execute($actor, $input->id, $nextRevision);
    $service->process($nextRun->id);
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $nextRun))->toThrow(ValidationException::class);
    expect($baseline->metadata['grain'])->toBe('One row per facility');
});

test('a provider register cannot bypass an existing tabular target contract', function () {
    [$actor, $input, $original, $service] = tabularScenario();
    $settings = $original->configuration;
    $settings['target_series'] = 'provider-register-'.$input->edition->warehouse_dataset_series_id;
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $warehouse = app(ExchangeDatasetService::class);
    $previous = $warehouse->admitBuiltIn($actor, $run);
    $provider = app(BuiltInPipelineService::class)->execute($actor, 'provider-register', $input->id, [
        'id_column' => 'id', 'name_column' => 'name',
    ]);

    expect($provider->status)->toBe('SUCCEEDED')
        ->and(fn () => $warehouse->admitBuiltIn($actor, $provider))->toThrow(ValidationException::class)
        ->and($warehouse->detail($actor, $previous)->records[0]['data']['identifier'])->toBe('0007');
});

test('a legacy workflow cannot bypass an existing tabular target contract', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $tabular = $service->execute($actor, $input->id, $revision);
    $service->process($tabular->id);
    $warehouse = app(ExchangeDatasetService::class);
    $previous = $warehouse->admitBuiltIn($actor, $tabular);
    $workflow = app(ProcessingWorkflowService::class)->configure($actor, [
        'name' => 'Legacy fixture', 'inputs' => [['name' => 'source']],
        'steps' => [['type' => 'union', 'input' => 'source', 'with' => 'source', 'output' => 'combined']],
        'outputs' => ['combined'],
    ]);
    $run = ProcessingRun::create([
        'processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $actor->id, 'country_code' => $actor->country_code, 'status' => 'RUNNING',
        'configuration' => ['name' => 'Legacy', 'version' => 1, 'steps' => [], 'exchange' => ['output' => [
            'dataset_key' => 'text-table', 'name' => 'Legacy', 'coverage' => '2027', 'requires_review' => false,
            'fields' => [['name' => 'other', 'type' => 'string', 'meaning' => 'Other']],
        ]]],
        'inputs' => [], 'parameters' => [], 'processor_versions' => [], 'findings' => [],
        'results' => ['output' => [['data' => ['other' => 'value']]]],
    ]);

    expect(fn () => $warehouse->admit($actor, $run))->toThrow(ValidationException::class)
        ->and($warehouse->detail($actor, $previous)->records[0]['data']['identifier'])->toBe('0007');
});

test('a manager records an explicit compatibility decision in a new draft', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $baseline = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    $draft = $service->saveDraft($actor, $input->id, $revision->configuration);
    $this->actingAs($actor);

    Livewire::test('pages::processing.tabular.edit', ['revision' => $draft->id])
        ->assertSee('Resolve a changed target contract')
        ->set('form.fields.1.meaning', 'Revised meaning')
        ->set('form.compatibilityBaselineId', $baseline->id)
        ->set('form.compatibilityReason', 'The new description clarifies the same field.')
        ->set('form.compatibilityAcknowledged', true)
        ->call('save')->assertHasNoErrors()
        ->assertSet('form.compatibilityAcknowledged', false);
    expect($draft->fresh()->configuration)->toMatchArray([
        'compatibility_baseline_id' => $baseline->id,
        'compatibility_reason' => 'The new description clarifies the same field.',
    ]);
});

test('newer versions produce notices without changing the selected input or revision', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $newInput = $input->replicate();
    $newInput->version_number = 2;
    $newInput->save();
    $settings = $revision->configuration;
    $settings['copied_from_revision_id'] = $revision->id;
    $successor = $service->makeAvailable($actor, $service->saveDraft($actor, $newInput->id, $settings));
    $settings['copied_from_revision_id'] = $successor->id;
    $later = $service->makeAvailable($actor, $service->saveDraft($actor, $newInput->id, $settings));
    $this->actingAs($actor);

    Livewire::test('pages::processing.tabular.start')
        ->set('versionId', $input->id)->set('revisionId', $revision->id)
        ->assertSee('Newer input versions are available')
        ->assertSee('Newer configuration revisions are available')
        ->assertSee('Available copies: #'.$later->id.', #'.$successor->id)
        ->assertSet('versionId', $input->id)->assertSet('revisionId', $revision->id)
        ->call('preview')->assertHasNoErrors();
    expect($service->runs($actor))->toBeEmpty();
});

test('a manager explicitly copies an available revision to a different lake series', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $second = app(WarehouseCollectionService::class)->collectOriginal($actor, [
        'source_name' => 'Another source', 'series_name' => 'Another series', 'coverage' => '2027',
    ], UploadedFile::fake()->createWithContent('another.csv', "id,name\n42,Other\n"));
    $this->actingAs($actor);

    Livewire::withQueryParams(['copy' => $revision->id])
        ->test('pages::processing.tabular.create')
        ->set('form.versionId', $second->id)
        ->call('save')->assertHasNoErrors();
    $copy = $service->revisions($actor)->firstWhere('reference_version_id', $second->id);
    expect($copy->configuration['copied_from_revision_id'])->toBe($revision->id)
        ->and($copy->warehouse_dataset_series_id)->not->toBe($input->edition->warehouse_dataset_series_id)
        ->and($copy->configuration['fields'][0])->toMatchArray($revision->configuration['fields'][0])
        ->and($copy->configuration['fields'][1])->toMatchArray($revision->configuration['fields'][1])
        ->and($copy->configuration['source_coverage'])->toBe('2027')
        ->and($revision->fresh()->configuration['source_coverage'])->toBe('2026');
});

test('a corrected header is blocked until a new revision resolves it without rewriting history', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $warehouse = app(ExchangeDatasetService::class);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $previous = $warehouse->admitBuiltIn($actor, $run);
    $warehouse->selectCurrent($actor, $previous);
    $corrected = app(WarehouseCollectionService::class)->collectOriginal(
        $actor, [], UploadedFile::fake()->createWithContent('correction.csv', "code,name\n0008,Other\n"), correction: $input,
    );
    expect($corrected->warehouse_dataset_edition_id)->toBe($input->warehouse_dataset_edition_id)
        ->and($service->preview($actor, $corrected->id, $revision)['findings'][0]['code'])->toBe('headers');
    $settings = $revision->configuration;
    $settings['expected_headers'] = ['code', 'name'];
    $settings['copied_from_revision_id'] = $revision->id;
    $resolved = $service->makeAvailable($actor, $service->saveDraft($actor, $corrected->id, $settings));
    expect($service->preview($actor, $corrected->id, $resolved)['rows'][0]['data']['identifier'])->toBe('0008')
        ->and($service->preview($actor, $input->id, $revision)['rows'][0]['data']['identifier'])->toBe('0007')
        ->and($service->runs($actor))->toHaveCount(1)
        ->and($warehouse->current($actor, $previous)?->id)->toBe($previous->id)
        ->and($warehouse->detail($actor, $previous)->records[0]['data']['identifier'])->toBe('0007');
});

test('changed or missing declared source meanings and units require a new revision', function (array $descriptions) {
    [$actor, $input, $original, $service] = tabularScenario();
    $described = $input->replicate();
    $described->version_number = 2;
    $described->pipeline_manifest = [...$input->pipeline_manifest, 'field_descriptions' => [
        ['name' => 'id', 'meaning' => 'Facility identifier', 'unit' => null],
        ['name' => 'name', 'meaning' => 'Facility name', 'unit' => null],
    ]];
    $described->save();
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $described->id, $original->configuration));
    $corrected = $described->replicate();
    $corrected->version_number = 3;
    $corrected->pipeline_manifest = [...$described->pipeline_manifest, 'field_descriptions' => $descriptions];
    $corrected->save();

    expect(fn () => $service->preview($actor, $corrected->id, $revision))->toThrow(ValidationException::class);
    $settings = $revision->configuration;
    $settings['copied_from_revision_id'] = $revision->id;
    $resolved = $service->makeAvailable($actor, $service->saveDraft($actor, $corrected->id, $settings));
    expect($service->preview($actor, $corrected->id, $resolved)['metadata_assurance'])->toBe($descriptions === [] ? 'UNVERIFIED' : 'VERIFIED')
        ->and($revision->fresh()->configuration['source_metadata'])->toBe($described->pipeline_manifest['field_descriptions']);
})->with([
    'changed meaning' => [[['name' => 'id', 'meaning' => 'Different identifier', 'unit' => null], ['name' => 'name', 'meaning' => 'Facility name', 'unit' => null]]],
    'changed unit' => [[['name' => 'id', 'meaning' => 'Facility identifier', 'unit' => 'code'], ['name' => 'name', 'meaning' => 'Facility name', 'unit' => null]]],
    'missing metadata' => [[]],
]);

test('managers configure typed fields and users inspect boolean and missing states with escaped evidence', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n0007,no\n0008,NA\n0009,<script>alert(1)</script>\n");
    $this->actingAs($actor);
    $draft = $service->saveDraft($actor, $input->id, $old->configuration);
    Livewire::test('pages::processing.tabular.edit', ['revision' => $draft->id])
        ->assertSee('Declared type')
        ->set('form.fields.1.type', 'boolean')
        ->set('form.trueTokens.1', 'yes')->set('form.falseTokens.1', 'no')->set('form.missingTokens.1', 'NA')
        ->set('form.excludeBlankRows', true)
        ->call('save')->assertHasNoErrors()->call('makeAvailable')->assertHasNoErrors();
    Livewire::test('pages::processing.tabular.start')
        ->set('versionId', $input->id)->set('revisionId', $draft->id)->call('preview')
        ->assertHasNoErrors()->assertSee('false')->assertSee('Missing (missing_token)')->assertSee('Invalid')
        ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    $run = $service->execute($actor, $input->id, $draft->fresh());
    $service->process($run->id);
    Livewire::test('pages::processing.tabular.show', ['run' => $run->id])
        ->assertSee('FAILED')->assertSee('invalid_type')->assertSee('&lt;script&gt;', false);
});

test('replacement fields do not inherit removed token rules', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n7,NA\n");
    $this->actingAs($actor);
    $draft = $service->saveDraft($actor, $input->id, $old->configuration);
    Livewire::test('pages::processing.tabular.edit', ['revision' => $draft->id])
        ->set('form.missingTokens.1', 'NA')->set('form.trueTokens.1', 'yes')->set('form.falseTokens.1', 'no')
        ->call('removeField')->call('addField')
        ->set('form.fields.1.position', 2)->set('form.fields.1.name', 'replacement')->set('form.fields.1.meaning', 'Name')
        ->call('save')->assertHasNoErrors();
    expect($service->preview($actor, $input->id, $draft->fresh())['rows'][0]['data']['replacement'])->toBe('NA');
});

test('managers cannot save ambiguous or lossy type contracts', function (array $rules) {
    [$actor, $input, $old, $service] = tabularScenario();
    $settings = $old->configuration;
    $settings['fields'][1] = array_merge($settings['fields'][1], $rules);
    expect(fn () => $service->saveDraft($actor, $input->id, $settings))->toThrow(ValidationException::class);
})->with([
    [['type' => 'decimal', 'decimal_separator' => ',', 'group_separator' => ',', 'precision' => 10, 'scale' => 2]],
    [['type' => 'decimal', 'decimal_separator' => '.', 'group_separator' => '', 'precision' => 2, 'scale' => 3]],
    [['type' => 'boolean', 'true_tokens' => ['yes'], 'false_tokens' => ['yes']]],
    [['type' => 'boolean', 'true_tokens' => ['yes'], 'false_tokens' => ['no'], 'missing_tokens' => ['no']]],
    [['type' => 'date', 'date_format' => 'guess']],
]);

test('parser findings locate the failing record rather than the preceding valid row', function () {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n7,Clinic\n8,\"broken");
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['findings'][0])->toMatchArray(['code' => 'quoting', 'record' => 3, 'line' => 3, 'offset' => 17]);
});

test('admitted typed detail and downloads preserve false and exact identifiers', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n0007,no\n0008,\n");
    $settings = $old->configuration;
    $settings['fields'][1] += ['type' => 'boolean', 'true_tokens' => ['yes'], 'false_tokens' => ['no']];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    $this->actingAs($actor);
    $this->get(route('exchange.datasets.show', $dataset))->assertSuccessful()->assertSee('false')->assertSee('Missing (empty)');
    $this->get(route('exchange.datasets.export', $dataset))->assertSuccessful()->assertStreamedContent("identifier,label\n0007,false\n0008,\n");
});

test('findings are capped while totals remain complete and structural failure marks partial totals', function (bool $malformed) {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n".str_repeat(",Name\n", 1005).($malformed ? '"broken' : ''));
    config(['tabular.limits.findings' => 2000]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('FAILED')->and($run->findings)->toHaveCount(1000)
        ->and($run->statistics['findings_truncated'])->toBeTrue()
        ->and($run->statistics['issue_counts']['required'])->toBe(1005)
        ->and($run->statistics['scan_complete'])->toBe(! $malformed)
        ->and($run->output)->toBe([]);
})->with([false, true]);

test('all excluded output blocks admission with complete counts and a bounded preview never claims emptiness', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n".str_repeat("7,Name\n", 1001));
    $settings = $old->configuration;
    $settings['exclusions'] = [['from' => 2, 'to' => 1002, 'reason' => 'Excluded source material']];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['scanned'])->toBe(1000)->and($preview['rows'])->toBe([])
        ->and($preview['bound_reached'])->toBeTrue()->and($preview['findings'])->toBe([]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('FAILED')->and($run->statistics['scan_complete'])->toBeTrue()
        ->and($run->statistics['issue_counts'])->toBe(['empty_output' => 1])
        ->and(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class);
});

test('strict conversion distinguishes missing invalid and zero without numeric loss', function (string $source, array $rules, mixed $expected, string $state) {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n0007,\"".str_replace('"', '""', $source)."\"\n");
    $settings = $old->configuration;
    $settings['fields'][1] = array_merge($settings['fields'][1], $rules);
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['rows'][0]['data']['label'])->toBe($expected)
        ->and($preview['rows'][0]['source_states']['label'])->toBe($state);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe($state === 'invalid' ? 'FAILED' : 'SUCCEEDED');
    if ($state === 'invalid') {
        expect($run->output)->toBe([])->and($run->statistics['scan_complete'])->toBeTrue()
            ->and($run->findings[0])->toMatchArray(['code' => 'invalid_type', 'record' => 2, 'source_column' => 2, 'state' => 'invalid'])
            ->and(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class);
    } else {
        expect(app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run)->records[0]['data']['label'])->toBe($expected);
    }
})->with([
    ['922337203685477580812345', ['type' => 'integer', 'group_separator' => ''], '922337203685477580812345', 'present'],
    ['0', ['type' => 'integer', 'group_separator' => ''], '0', 'present'],
    ['', ['type' => 'integer', 'group_separator' => ''], null, 'empty'],
    [' NA ', ['type' => 'integer', 'group_separator' => '', 'trim' => true, 'missing_tokens' => ['NA']], null, 'missing_token'],
    ['1e3', ['type' => 'integer', 'group_separator' => ''], null, 'invalid'],
    ['12,34', ['type' => 'integer', 'group_separator' => ','], null, 'invalid'],
    ['9007199254740993.01', ['type' => 'decimal', 'group_separator' => '', 'decimal_separator' => '.', 'precision' => 18, 'scale' => 2], '9007199254740993.01', 'present'],
    ['1.001', ['type' => 'decimal', 'group_separator' => '', 'decimal_separator' => '.', 'precision' => 18, 'scale' => 2], null, 'invalid'],
    ['1000.00', ['type' => 'decimal', 'group_separator' => '', 'decimal_separator' => '.', 'precision' => 5, 'scale' => 2], null, 'invalid'],
    ['29/02/2024', ['type' => 'date', 'date_format' => 'd/m/Y'], '2024-02-29', 'present'],
    ['29/02/2023', ['type' => 'date', 'date_format' => 'd/m/Y'], null, 'invalid'],
    ['2024-01-01 12:00:00', ['type' => 'date', 'date_format' => 'Y-m-d'], null, 'invalid'],
    ['no', ['type' => 'boolean', 'true_tokens' => ['yes'], 'false_tokens' => ['no']], false, 'present'],
    ['yes', ['type' => 'boolean', 'true_tokens' => ['yes'], 'false_tokens' => ['no']], true, 'present'],
    ['1', ['type' => 'boolean', 'true_tokens' => ['yes'], 'false_tokens' => ['no']], null, 'invalid'],
]);

test('composite keys block duplicate or missing keys after conversion including beyond preview', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n".implode('', array_map(fn ($id) => "$id,A\n", range(1, 100)))."01,A\n102,\n");
    $settings = $old->configuration;
    $settings['fields'][0] += ['type' => 'integer', 'group_separator' => ''];
    $settings['unique_key'] = ['identifier', 'label'];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    expect($service->preview($actor, $input->id, $revision)['findings'])->toBe([]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('FAILED')->and($run->output)->toBe([])
        ->and($run->statistics['included'])->toBe(102)->and($run->statistics['scan_complete'])->toBeTrue()
        ->and($run->statistics['issue_counts'])->toBe(['duplicate_key' => 1, 'missing_key' => 1])
        ->and($run->statistics['rule_counts']['unique_key'])->toBe(102)
        ->and($run->findings[0])->toMatchArray(['record' => 102, 'first_record' => 2, 'rule' => 'unique_key']);
    $this->actingAs($actor);
    Livewire::test('pages::processing.tabular.show', ['run' => $run->id])
        ->assertSee('Key fields: identifier, label')->assertSee('First conflicting source record: 2');
});

test('coordinate and blank exclusions preserve overlaps and trimming counts without renumbering rows', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\nTitle\n,\n0007, Clinic \nFooter\n");
    $settings = $old->configuration;
    $settings['exclusions'] = [['from' => 2, 'to' => 3, 'reason' => 'title'], ['from' => 3, 'to' => 3, 'reason' => 'separator'], ['from' => 5, 'to' => 5, 'reason' => 'footer']];
    $settings['exclude_blank_rows'] = true;
    $settings['fields'][1]['trim'] = true;
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['findings'])->toBe([])
        ->and($preview['rows'][0]['data'])->toBe(['identifier' => '0007', 'label' => 'Clinic'])
        ->and($preview['rows'][0]['lineage']['record'])->toBe(4)
        ->and($preview['excluded_records'][2]['reasons'])->toHaveCount(3)
        ->and($preview['rule_counts']['fields.label.trim'])->toBe(1)
        ->and($preview['rule_counts']['exclusions.0'])->toBe(2);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('SUCCEEDED')->and($run->statistics['excluded_records'])->toBe($preview['excluded_records']);
});

test('declared types preserve exact values and configured order through preview execution and admission', function () {
    [$actor, $input, $old, $service] = tabularScenario("id,name\n0007,\"1.234,50\"\n0008,\"0,00\"\n");
    $settings = $old->configuration;
    $settings['fields'] = [
        ['position' => 2, 'name' => 'amount', 'meaning' => 'Amount', 'required' => true, 'type' => 'decimal',
            'decimal_separator' => ',', 'group_separator' => '.', 'precision' => 24, 'scale' => 2, 'unit' => 'ETB'],
        ['position' => 1, 'name' => 'identifier', 'meaning' => 'Identifier', 'required' => true, 'type' => 'text'],
    ];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['findings'])->toBe([])
        ->and($preview['rows'][0]['data'])->toBe(['amount' => '1234.50', 'identifier' => '0007'])
        ->and($preview['rows'][1]['data']['amount'])->toBe('0.00');
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('SUCCEEDED')->and($run->output[0]['data'])->toBe($preview['rows'][0]['data']);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    expect($dataset->records)->toBe($run->output)
        ->and($dataset->metadata['fields'][0])->toMatchArray(['type' => 'decimal', 'unit' => 'ETB', 'precision' => 24, 'scale' => 2]);
});

function tabularScenario(string $bytes = "id,name\n0007,Clinic\n", bool $review = false, bool $governed = false): array
{
    Storage::fake('local');
    Queue::fake();
    $actor = User::factory()->create();
    $actor->assignRole('administrator');
    $lake = app(WarehouseCollectionService::class);
    $file = UploadedFile::fake()->createWithContent('table.csv', $bytes);
    $grant = null;
    if ($governed) {
        $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export', 'retention']]);
        $grant->authorizedUsers()->attach($actor);
        $input = $lake->collect($actor, ['grant_id' => $grant->id, 'series_name' => 'Tables', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], $file);
    } else {
        $input = $lake->collectOriginal($actor, ['source_name' => 'Source', 'series_name' => 'Tables', 'coverage' => '2026'], $file);
    }
    $service = app(TabularPreparationService::class);
    $settings = [
        'name' => 'Text table', 'target_series' => 'text-table', 'description' => 'Identifiers and names',
        'expected_headers' => ['id', 'name'], 'coverage' => null, 'requires_review' => $review,
        'fields' => [
            ['position' => 1, 'name' => 'identifier', 'meaning' => 'Identifier', 'required' => true],
            ['position' => 2, 'name' => 'label', 'meaning' => 'Name', 'required' => false],
        ],
    ];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));

    return [$actor, $input, $revision, $service, $grant];
}

test('explicit CSV dialects preserve decoded values and original coordinates through admission', function (string $encoding, string $delimiter, string $bom) {
    $text = "id{$delimiter}name\r\n0007{$delimiter}\"Café\r\n\"\"Clinic\"\"\"\r\n0008{$delimiter}Next\r\n";
    $bytes = $bom.mb_convert_encoding($text, $encoding, 'UTF-8');
    [$actor, $input, $original, $service] = tabularScenario($bytes);
    $settings = $original->configuration;
    $settings['parser'] = ['format' => 'CSV', 'encoding' => $encoding, 'delimiter' => $delimiter, 'header_record' => 1];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['findings'])->toBe([])
        ->and($preview['rows'][0]['data'])->toBe(['identifier' => '0007', 'label' => "Café\r\n\"Clinic\""])
        ->and($preview['rows'][0]['lineage']['offset'])->toBe(strlen($bom.mb_convert_encoding("id{$delimiter}name\r\n", $encoding, 'UTF-8')))
        ->and($preview['rows'][1]['lineage']['record'])->toBe(3)
        ->and($preview['rows'][1]['lineage']['line'])->toBe(4);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->configuration['parser'])->toBe($settings['parser']);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    expect($dataset->records)->toBe($run->output)
        ->and(Storage::disk($input->storageDisk())->get($input->file_path))->toBe($bytes)
        ->and($original->fresh()->configuration['parser']['encoding'])->toBe('UTF-8');
})->with([
    ['UTF-8', ',', ''], ['UTF-8', ';', "\xEF\xBB\xBF"],
    ['UTF-16LE', "\t", "\xFF\xFE"], ['UTF-16BE', '|', "\xFE\xFF"],
    ['UTF-16LE', ';', ''], ['UTF-16BE', ',', ''],
    ['Windows-1252', ';', ''], ['ISO-8859-1', '|', ''],
]);

test('later and irregular headers retain positional labels and explicit output names', function () {
    [$actor, $input, $old, $service] = tabularScenario("Report title\n,,name,name\n0007,A,B,C\n");
    $settings = $old->configuration;
    $settings['parser']['header_record'] = 2;
    $settings['expected_headers'] = ['', '', 'name', 'name'];
    $settings['fields'][1]['position'] = 4;
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['findings'])->toBe([])
        ->and($preview['rows'][0]['data'])->toBe(['identifier' => '0007', 'label' => 'C'])
        ->and($preview['rows'][0]['lineage']['record'])->toBe(3)
        ->and($preview['source_columns'])->toBe([
            ['position' => 1, 'label' => ''], ['position' => 2, 'label' => ''],
            ['position' => 3, 'label' => 'name'], ['position' => 4, 'label' => 'name'],
        ])
        ->and($preview['excluded_records'][0])->toMatchArray(['record' => 1, 'reason' => 'before_header']);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('SUCCEEDED');
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    expect($dataset->records[0]['data']['label'])->toBe('C');
    $settings['fields'][1]['name'] = 'identifier';
    expect(fn () => $service->saveDraft($actor, $input->id, $settings))->toThrow(ValidationException::class);
});

test('explicit dialect failures block preview and admission without fallback or changing originals', function (string $bytes, string $encoding, string $delimiter, string $code) {
    [$actor, $input, $old, $service] = tabularScenario($bytes);
    $settings = $old->configuration;
    $settings['parser']['encoding'] = $encoding;
    $settings['parser']['delimiter'] = $delimiter;
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['scan_complete'])->toBeFalse()->and(array_column($preview['findings'], 'code'))->toContain($code);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('FAILED')->and($run->output)->toBe([])
        ->and(array_column($run->findings, 'code'))->toContain($code)
        ->and(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class)
        ->and(Storage::disk($input->storageDisk())->get($input->file_path))->toBe($bytes);
})->with([
    ["\xFF\xFEi\0d\0", 'UTF-8', ',', 'bom'],
    ["\xEF\xBB\xBFid,name\n", 'Windows-1252', ',', 'bom'],
    ["\xFE\xFF\0i\0d", 'UTF-16LE', ',', 'bom'],
    ["\xFF\xFE\x00\x00", 'UTF-16LE', ',', 'bom'],
    ["id,name\n7,\xC3\n", 'UTF-8', ',', 'encoding'],
    ["i\0d\0,\0n\0a\0m\0e\0\n\0\x00\xD8", 'UTF-16LE', ',', 'encoding'],
    ["\0i\0d\0,\0n\0a\0m\0e\0\n\xDC\x00", 'UTF-16BE', ',', 'encoding'],
    ["i\0d", 'UTF-16LE', ',', 'encoding'],
    ["id;name\n7;\x81\n", 'Windows-1252', ';', 'encoding'],
    ["id;name\n7;\"bad\"tail\n", 'UTF-8', ';', 'quoting'],
    ["id|name\n7|un\"quoted\n", 'UTF-8', '|', 'quoting'],
    ["id\tname\n7\t\"unterminated", 'UTF-8', "\t", 'quoting'],
    ["id;name\n7;A;extra\n", 'UTF-8', ';', 'width'],
    ["id;name\n7;A\n", 'UTF-8', ',', 'headers'],
]);

test('CSV header and decoded cell limits bound reading without truncating originals', function () {
    [$actor, $input, $old, $service] = tabularScenario(str_repeat("Title\n", 1000)."id,name\n7,Clinic\n");
    $settings = $old->configuration;
    $settings['parser']['header_record'] = 1001;
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['bound_reached'])->toBeTrue()->and($preview['scanned'])->toBe(1000)
        ->and($preview['findings'])->toBe([])->and($preview['rows'])->toBe([]);
    config(['tabular.limits.records' => 1000]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('FAILED')->and(array_column($run->fresh()->findings, 'code'))->toContain('record_limit');
});

test('decoded legacy cells enforce UTF-8 byte limits rather than encoded source length', function () {
    [$actor, $input, $old, $service] = tabularScenario("id;name\n7;\xE9\xE9\xE9\n");
    $settings = $old->configuration;
    $settings['parser']['encoding'] = 'ISO-8859-1';
    $settings['parser']['delimiter'] = ';';
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    config(['tabular.limits.cell_bytes' => 6]);
    expect($service->preview($actor, $input->id, $revision)['findings'])->toBe([]);
    config(['tabular.limits.cell_bytes' => 5]);
    $preview = $service->preview($actor, $input->id, $revision);
    expect(array_column($preview['findings'], 'code'))->toContain('cell_limit');
});

test('a preview stops at its scan bound even when all sampled records precede the header', function () {
    [$actor, $input, $old, $service] = tabularScenario(str_repeat("Title\n", 1000).'"unterminated');
    $settings = $old->configuration;
    $settings['parser']['header_record'] = 1001;
    $revision = $service->saveDraft($actor, $input->id, $settings);
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['bound_reached'])->toBeTrue()->and($preview['findings'])->toBe([])
        ->and($preview['scanned'])->toBe(1000);
});

test('unsupported or incomplete CSV declarations cannot become revisions', function (array $parser) {
    [$actor, $input, $old, $service] = tabularScenario();
    $settings = $old->configuration;
    $settings['parser'] = $parser;
    expect(fn () => $service->saveDraft($actor, $input->id, $settings))->toThrow(ValidationException::class);
})->with([
    [['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => '', 'header_record' => 1]],
    [['format' => 'CSV', 'encoding' => 'auto', 'delimiter' => ',', 'header_record' => 1]],
    [['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => ' ', 'header_record' => 1]],
    [['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => ',', 'header_record' => [1, 2]]],
    [['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => ',']],
]);

test('headerless preparation requires acknowledged weaker assurance and retains the first record', function () {
    [$actor, $input, $old, $service] = tabularScenario("0007,Clinic\n0008,Next\n");
    $settings = $old->configuration;
    $settings['parser']['header_record'] = null;
    $settings['expected_headers'] = [];
    $settings['expected_width'] = 2;
    expect(fn () => $service->saveDraft($actor, $input->id, $settings))->toThrow(ValidationException::class);
    $settings['headerless_acknowledged'] = true;
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['findings'])->toBe([])
        ->and($preview['structural_assurance'])->toBe('HEADERLESS_ACKNOWLEDGED')
        ->and($preview['rows'][0]['data']['identifier'])->toBe('0007')
        ->and($preview['rows'][0]['lineage'])->toMatchArray(['record' => 1, 'offset' => 0, 'line' => 1]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('SUCCEEDED');
    expect(app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run)->records)->toHaveCount(2);
});

test('a manager makes an immutable series scoped text preparation revision available', function () {
    Storage::fake('local');
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $version = app(WarehouseCollectionService::class)->collectOriginal($manager, [
        'source_name' => 'Source', 'series_name' => 'Facilities', 'coverage' => '2026',
    ], UploadedFile::fake()->createWithContent('table.csv', "id,name\n0007,Clinic\n"));
    $service = app(TabularPreparationService::class);
    $draft = $service->saveDraft($manager, $version->id, [
        'name' => 'Facilities', 'target_series' => 'facilities', 'description' => 'Facility identifiers',
        'expected_headers' => ['id', 'name'], 'coverage' => null, 'requires_review' => false,
        'fields' => [
            ['position' => 2, 'name' => 'label', 'meaning' => 'Facility name', 'required' => true],
            ['position' => 1, 'name' => 'identifier', 'meaning' => 'Facility identifier', 'required' => true],
        ],
    ]);
    $revision = $service->makeAvailable($manager, $draft);

    expect($revision->status)->toBe('AVAILABLE')
        ->and($revision->configuration['fields'][0]['name'])->toBe('label')
        ->and(fn () => $revision->update(['name' => 'Changed']))->toThrow(LogicException::class);

    $preview = $service->preview($manager, $version->id, $revision);
    expect($preview['sample_only'])->toBeTrue()
        ->and($preview['findings'])->toBe([])
        ->and($preview['rows'][0]['data'])->toBe(['label' => 'Clinic', 'identifier' => '0007'])
        ->and($preview['rows'][0]['lineage']['record'])->toBe(2);

    Queue::fake();
    $run = $service->execute($manager, $version->id, $revision);
    expect($run->status)->toBe('QUEUED');
    Queue::assertPushed(PrepareTabularDataset::class);
    (new PrepareTabularDataset($run->id))->handle($service);
    $run = $service->view($manager, $run);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->output[0]['data'])->toBe(['label' => 'Clinic', 'identifier' => '0007']);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($manager, $run);
    expect($dataset->records)->toBe($run->output)
        ->and($dataset->is_current)->toBeFalse()
        ->and(app(ExchangeDatasetService::class)->admitBuiltIn($manager, $run)->id)->toBe($dataset->id);
    expect(app(ExchangeDatasetService::class)->preview($manager, $dataset)[0]['data']['identifier'])->toBe('0007');
});

test('invalid text tables fail completely without changing originals', function (string $bytes, string $code) {
    [$actor, $input, $revision, $service] = tabularScenario($bytes);
    $run = $service->execute($actor, $input->id, $revision);
    (new PrepareTabularDataset($run->id))->handle($service);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('FAILED')->and($run->output)->toBe([])
        ->and(array_column($run->findings, 'code'))->toContain($code)
        ->and(Storage::disk($input->storageDisk())->get($input->file_path))->toBe($bytes)
        ->and(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class);
})->with([
    'required' => ["id,name\n,Missing\n", 'required'],
    'unterminated' => ["id,name\n7,\"unclosed\n", 'quoting'],
    'bare quote' => ["id,name\n7,a\"b\n", 'quoting'],
    'trailing quote content' => ["id,name\n7,\"a\"b\n", 'quoting'],
    'encoding' => ["id,name\n7,\xFF\n", 'encoding'],
    'width' => ["id,name\n7,Name,Extra\n", 'width'],
    'header drift' => ["code,name\n7,Name\n", 'headers'],
    'empty' => ["id,name\n", 'empty_output'],
]);

test('preview is bounded and does not validate later records', function () {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n".str_repeat("0007,Clinic\n", 100).",Missing\n");
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['rows'])->toHaveCount(100)->and($preview['scan_complete'])->toBeFalse()->and($preview['bound_reached'])->toBeTrue();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($service->view($actor, $run)->status)->toBe('FAILED');
});

test('resource limits block rather than truncate candidates', function (string $limit, int $value, string $code) {
    [$actor, $input, $revision, $service] = tabularScenario();
    config(["tabular.limits.{$limit}" => $value]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('FAILED')->and($run->fresh()->output)->toBe([])
        ->and(array_column($run->fresh()->findings, 'code'))->toContain($code);
})->with([
    ['bytes', 10, 'byte_limit'], ['records', 0, 'record_limit'], ['columns', 1, 'column_limit'],
    ['cell_bytes', 3, 'cell_limit'], ['record_bytes', 5, 'record_limit'], ['selected_columns', 1, 'selected_column_limit'],
    ['memory_bytes', 1, 'memory_limit'],
]);

test('cancelled expired and interrupted jobs cannot create late output', function (string $action) {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    if ($action === 'cancel') {
        $service->cancel($actor, $run);
    } elseif ($action === 'timeout') {
        $this->travel(6)->minutes();
    } else {
        BuiltInPipelineRun::query()->whereKey($run->id)->update(['status' => 'RUNNING']);
        (new PrepareTabularDataset($run->id))->failed(new RuntimeException('Worker was interrupted'));
    }
    $service->process($run->id);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe(match ($action) {
        'cancel' => 'CANCELLED', 'timeout' => 'TIMED_OUT', default => 'FAILED'
    })
        ->and($run->fresh()->output)->toBe([]);
})->with(['cancel', 'timeout', 'interruption']);

test('an executor can cancel queued work after losing permissions', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    $actor->syncRoles([]);

    $service->cancel($actor->fresh(), $run);

    expect($run->fresh()->status)->toBe('CANCELLED');
});

test('a queued timeout records its deadline issue count', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    DB::table('built_in_pipeline_runs')->where('id', $run->id)->update(['deadline_at' => now()->subSecond()]);

    $service->expire();

    expect($run->fresh()->status)->toBe('TIMED_OUT')
        ->and($run->fresh()->statistics['issue_counts']['deadline'])->toBe(1);
});

test('a stopped scan retains incomplete diagnostics without creating a candidate', function (string $stop) {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n,Invalid\n".str_repeat("0007,Clinic\n", 30));
    $run = $service->execute($actor, $input->id, $revision);
    $checks = 0;
    $cancelled = false;
    DB::listen(function ($query) use (&$checks, &$cancelled, $service, $actor, $run, $stop): void {
        if ($cancelled || ! str_contains(strtolower($query->sql), 'select * from "built_in_pipeline_runs"')) {
            return;
        }
        if (++$checks === 16) {
            $cancelled = true;
            if ($stop === 'CANCELLED') {
                $service->cancel($actor, $run);
            } else {
                DB::table('built_in_pipeline_runs')->where('id', $run->id)->update(['deadline_at' => now()->subSecond()]);
                $service->expire();
            }
        }
    });

    $service->process($run->id);
    $result = $service->view($actor, $run);
    expect($cancelled)->toBeTrue()
        ->and($result->status)->toBe($stop)
        ->and($result->output)->toBe([])
        ->and($result->statistics['scan_complete'])->toBeFalse()
        ->and($result->statistics['included'])->toBeGreaterThan(0)
        ->and(collect($result->findings)->pluck('code')->all())->toContain('required');
    if ($stop === 'TIMED_OUT') {
        expect(collect($result->findings)->pluck('code')->all())->toContain('deadline')
            ->and($result->statistics['issue_counts']['deadline'])->toBe(1);
    }
})->with(['CANCELLED', 'TIMED_OUT']);

test('duplicate delivery does not cancel a worker that already claimed its run', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    BuiltInPipelineRun::query()->whereKey($run->id)->update(['status' => 'RUNNING']);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('RUNNING')->and($run->fresh()->output)->toBe([]);
});

test('malformed preview is incomplete rather than a validated empty source', function () {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n7,\"broken");
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['scan_complete'])->toBeFalse()
        ->and(array_column($preview['findings'], 'code'))->toContain('quoting');
});

test('admission rechecks original bytes after a successful run', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    Storage::disk($input->storageDisk())->put($input->file_path, "id,name\n0007,Changed\n");
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))
        ->toThrow(ValidationException::class, 'checksum');
});

test('successful redelivery is idempotent and another logical run is explicit', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    expect(fn () => $service->execute($actor, $input->id, $revision))->toThrow(ValidationException::class);
    $service->process($run->id);
    $snapshot = $run->fresh()->toArray();
    $service->process($run->id);
    expect($run->fresh()->toArray())->toBe($snapshot);
    $next = $service->execute($actor, $input->id, $revision);
    expect($next->id)->not->toBe($run->id)->and($next->status)->toBe('QUEUED');
});

test('required review blocks admission and catalogue viewing is not admission authority', function () {
    [$actor, $input, $revision, $service] = tabularScenario(review: true);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class, 'Independent review');
    $actor->syncRoles(['exchange-analyst']);
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor->fresh(), $run))->toThrow(HttpException::class);
});

test('private and cross-country callers cannot disclose or execute a prepared input', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $other = User::factory()->create();
    $other->assignRole('administrator');
    expect(fn () => $service->preview($other, $input->id, $revision))->toThrow(HttpException::class)
        ->and(fn () => $service->execute($other, $input->id, $revision))->toThrow(HttpException::class);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect(fn () => $service->view($other, $run))->toThrow(HttpException::class);
    $actor->update(['country_code' => 'KEN']);
    expect(fn () => $service->view($actor->fresh(), $run))->toThrow(HttpException::class);
});

test('queued work rechecks current operation authority and preserves no output on revocation', function () {
    [$actor, $input, $revision, $service, $grant] = tabularScenario(governed: true);
    $run = $service->execute($actor, $input->id, $revision);
    $grant->update(['operations' => ['access']]);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('FAILED')->and($run->fresh()->output)->toBe([]);
    expect($service->view($actor, $run)->status)->toBe('FAILED');
});

test('a source-authorized manager can inspect a run without transformation authority', function () {
    [$actor, $input, $revision, $service, $grant] = tabularScenario(governed: true);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $grant->authorizedUsers()->attach($manager);
    $queued = $service->execute($actor, $input->id, $revision);
    $grant->update(['operations' => ['access', 'reuse']]);

    expect($service->view($manager, $run)->output[0]['data']['identifier'])->toBe('0007')
        ->and($service->view($actor, $run)->output[0]['data']['identifier'])->toBe('0007')
        ->and(fn () => $service->cancel($manager, $queued))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->execute($manager, $input->id, $revision))->toThrow(AuthorizationException::class);
    $service->cancel($actor, $queued);
    expect($queued->fresh()->status)->toBe('CANCELLED');

    $grant->update(['concepts' => ['another-concept']]);
    expect($service->view($manager, $run)->getAttribute('audit_redacted'))->toBeTrue();
    $grant->update(['concepts' => ['budget']]);
    $grant->authorizedUsers()->detach($manager);
    expect($service->view($manager, $run)->getAttribute('audit_redacted'))->toBeTrue();
});

test('preparation reads the pinned originals disk even if the default disk changes', function () {
    Storage::fake('source-originals');
    Storage::fake('other-default');
    config(['filesystems.default' => 'source-originals']);
    $actor = User::factory()->create();
    $actor->assignRole('administrator');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($actor);
    $original = "id,name\n0007,Correct\n";
    $input = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Tables', 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('table.csv', $original));
    $service = app(TabularPreparationService::class);
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, [
        'name' => 'Table', 'target_series' => 'table', 'description' => 'Text table',
        'expected_headers' => ['id', 'name'], 'coverage' => null, 'requires_review' => false,
        'fields' => [['position' => 1, 'name' => 'identifier', 'meaning' => 'ID', 'required' => true]],
    ]));
    config(['filesystems.default' => 'other-default']);
    Storage::disk('other-default')->put($input->file_path, "id,name\n9,Wrong\n");
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data']['identifier'])->toBe('0007')
        ->and(Storage::disk('source-originals')->get($input->file_path))->toBe($original);
});

test('retention disposal includes candidates diagnostics and admitted values', function () {
    [$actor, $input, $revision, $service, $grant] = tabularScenario(governed: true);
    $grant->update(['operations' => [...$grant->operations, 'retention']]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    $governance = app(SourceAuthorizationGrantService::class);
    $withdrawal = $governance->withdraw($actor, $grant, ['concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention']], 'Dispose of all retained source material.');
    expect($governance->impact($actor, $grant)['built_in_run'])->toContain($run->id);
    $governance->reviewRetention($actor, $withdrawal, 'purge', 'This single-input material is isolated.');
    expect($run->fresh()->output)->toBe([])->and($run->fresh()->findings)->toBe([])
        ->and($run->fresh()->configuration)->toBe([])->and($dataset->fresh()->records)->toBe([])
        ->and(Storage::disk($input->storageDisk())->exists($input->file_path))->toBeFalse()
        ->and($run->fresh()->input_checksum)->toBe($input->checksum);
});

test('manager and executor screens expose explicit configuration preview execution and admission actions', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $this->actingAs($actor)->get(route('processing.tabular.index'))->assertSuccessful()->assertSee('Tabular dataset preparation');
    Livewire::test('pages::processing.tabular.start')
        ->set('versionId', $input->id)->set('revisionId', $revision->id)
        ->call('preview')->assertHasNoErrors()->assertSee('Sample only')->assertSee('0007')
        ->call('execute')->assertHasNoErrors();
    $run = BuiltInPipelineRun::query()->sole();
    $service->process($run->id);
    Livewire::test('pages::processing.tabular.show', ['run' => $run->id])
        ->assertSee('SUCCEEDED')->assertSee('0007')->call('admit')->assertHasNoErrors()->assertSee('Admitted');
    $this->get(route('processing.tabular.create'))->assertSuccessful()->assertSee('Expected source headers');
    $this->get(route('processing.tabular.edit', $revision))->assertSuccessful()->assertSee('Immutable available revision');
});

test('managers configure dialects and headerless assurance through the accessible form', function () {
    [$actor, $input] = tabularScenario("0007;Café\n");
    $this->actingAs($actor);
    $page = Livewire::test('pages::processing.tabular.create')
        ->assertSee('CSV encoding')->assertSee('CSV delimiter')
        ->set('form.versionId', $input->id)->set('form.name', 'Legacy CSV')
        ->set('form.targetSeries', 'legacy-csv')->set('form.description', 'Legacy names')
        ->set('form.delimiter', ';')->set('form.encoding', 'UTF-8')
        ->set('form.headerMode', 'none')->set('form.expectedWidth', 2)
        ->set('form.fields.0.name', 'identifier')->set('form.fields.0.meaning', 'Identifier')
        ->call('save')->assertHasErrors();
    $page->set('form.headerlessAcknowledged', true)->call('save')->assertHasNoErrors();
    $draft = app(TabularPreparationService::class)->revisions($actor)->first();
    expect($draft->configuration['parser'])->toBe(['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => ';', 'header_record' => null]);
    Livewire::test('pages::processing.tabular.edit', ['revision' => $draft->id])
        ->assertSet('form.headerMode', 'none')->assertSet('form.expectedWidth', 2)
        ->assertSet('form.headerlessAcknowledged', true)->assertSet('form.delimiter', ';');
    Livewire::test('pages::processing.tabular.start')
        ->set('versionId', $input->id)->set('revisionId', $draft->id)
        ->call('preview')->assertHasNoErrors()->assertSee('weaker structural assurance')->assertSee('0007');
});

test('a manager can round trip multiline and blank header labels without changing their positions', function () {
    [$actor, $input, $old, $service] = tabularScenario("\"Facility\nname\",,id\nClinic,,0007\n");
    $this->actingAs($actor);
    $settings = $old->configuration;
    $settings['expected_headers'] = ["Facility\nname", '', 'id'];
    $settings['fields'][0]['position'] = 3;
    $settings['fields'][1]['position'] = 1;
    $draft = $service->saveDraft($actor, $input->id, $settings);
    Livewire::test('pages::processing.tabular.edit', ['revision' => $draft->id])
        ->assertSet('form.headers', ["Facility\nname", '', 'id'])
        ->call('save')->assertHasNoErrors()->call('makeAvailable')->assertHasNoErrors();
    expect($service->preview($actor, $input->id, $draft->fresh())['rows'][0]['data'])
        ->toBe(['identifier' => '0007', 'label' => 'Clinic']);
});

test('the record limit stops before decoding an excess malformed record', function () {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n7,Clinic\n\"unterminated");
    config(['tabular.limits.records' => 2]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect(array_column($run->fresh()->findings, 'code'))->toBe(['record_limit']);
});

test('an exact record limit accepts UTF-16 surrogate pairs and all CSV record endings', function (string $ending) {
    $bytes = mb_convert_encoding("id,name{$ending}0007,Clinic 🏥{$ending}", 'UTF-16LE', 'UTF-8');
    [$actor, $input, $old, $service] = tabularScenario($bytes);
    $settings = $old->configuration;
    $settings['parser']['encoding'] = 'UTF-16LE';
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));
    config(['tabular.limits.records' => 2]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data']['label'])->toBe('Clinic 🏥');
})->with(["\n", "\r\n", "\r"]);
