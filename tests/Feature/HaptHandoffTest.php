<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\ProcessingWorkflow;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\HaptHandoffService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

test('a pinned lake original produces a reviewable HAPT handoff and paired workbook export', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $runner = User::factory()->create();
    $reviewer = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE',
        'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach([$manager->id, $runner->id, $reviewer->id]);
    $version = app(WarehouseCollectionService::class)->collect($runner,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024',
            'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "line,ccy,value\n001,ETB,12.50\n002,ETB,4.25\n"));
    $this->actingAs($manager)->get(route('processing.pipelines.index'))->assertSuccessful()->assertSee('HAPT handoff');
    $this->get(route('processing.hapt.start'))->assertSuccessful()->assertSee('Amount column');
    $service = app(HaptHandoffService::class);
    Livewire::actingAs($manager)->test('pages::processing.hapt.start')
        ->set('versionId', $version->id)->set('name', 'Budget handoff')
        ->set('targetSeries', 'budget-hapt')->set('amountColumn', 'value')
        ->set('currencyColumn', 'ccy')->set('budgetColumn', 'line')
        ->set('dataType', 'Government')->set('collectionMethod', 'File import')
        ->call('configure')->assertHasNoErrors()->assertSee('recipe saved');
    $recipe = ProcessingWorkflow::query()->sole();
    $run = $service->execute($runner, $recipe);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results[HaptHandoffService::OUTPUT])->toHaveCount(2)
        ->and(ExchangeAdmissionReview::query()->count())->toBe(1);
    expect($this->actingAs($runner)->get(route('processing.hapt.show', $run))->status())->toBe(200, 'Run detail is available to its owner.');
    $review = ExchangeAdmissionReview::query()->sole();
    app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', 'The prepared source and field meanings were reviewed.');
    $dataset = ExchangeDataset::query()->sole();
    expect($dataset->metadata['handoff']['source_name'])->toBe($version->edition->series->dataSource->name)
        ->and($dataset->records)->toHaveCount(2);
    $detail = $this->actingAs($manager)->get(route('exchange.datasets.show', $dataset));
    $detail->assertSuccessful()->assertSee('Export HAPT handoff');
    $handoffLink = explode('>', (string) str($detail->getContent())->after('href="'.route('exchange.datasets.hapt-export', $dataset).'"'), 2)[0];
    expect($handoffLink)->not->toContain('wire:navigate');
    $response = $this->get(route('exchange.datasets.hapt-export', $dataset));
    $response->assertSuccessful()->assertDownload('hapt-handoff-'.$dataset->id.'.zip');
    $zip = new ZipArchive;
    expect($zip->open($response->baseResponse->getFile()->getPathname()))->toBeTrue();
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    expect($manifest['row_count'])->toBe(2)
        ->and($manifest['totals_by_currency']['ETB'])->toBe('16.75')
        ->and($manifest['contract'])->toContain('unverified')
        ->and($zip->getFromName('source-register.xlsx'))->not->toBeFalse()
        ->and($zip->getFromName('expenditures.xlsx'))->not->toBeFalse();
    $directory = sys_get_temp_dir().'/hapt-test-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        $zip->extractTo($directory, ['source-register.xlsx', 'expenditures.xlsx']);
        $register = SimpleExcelReader::create($directory.'/source-register.xlsx')->getRows()->first();
        $rows = SimpleExcelReader::create($directory.'/expenditures.xlsx')->getRows()->all();
        expect($register['Data source'])->toBe($dataset->metadata['handoff']['source_name'])
            ->and($register['Data type'])->toBe('Government')
            ->and($rows)->toHaveCount(2)
            ->and($rows[0]['Data Source Name'])->toBe($register['Data source'])
            ->and($rows[0]['Amount'])->toBe('12.50')
            ->and($rows[0]['Budget Line'])->toBe('001');
    } finally {
        unlink($directory.'/source-register.xlsx');
        unlink($directory.'/expenditures.xlsx');
        rmdir($directory);
    }
    $zip->close();
    $this->actingAs(User::factory()->create())->get(route('exchange.datasets.hapt-export', $dataset))->assertForbidden();
});

test('a HAPT handoff refuses an unauthorized original and missing mapped columns', function () {
    Storage::fake(config('filesystems.default'));
    $owner = User::factory()->create();
    $manager = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE',
        'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($owner);
    $version = app(WarehouseCollectionService::class)->collect($owner,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024',
            'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "line,ccy,value\n001,ETB,12.50\n"));
    $settings = ['name' => 'Budget', 'target_series' => 'budget-hapt',
        'amount_column' => 'missing', 'currency_column' => 'ccy', 'budget_column' => 'line',
        'data_type' => 'Government', 'collection_method' => 'File import'];
    expect(fn () => app(HaptHandoffService::class)->configure($manager, $version->id, $settings))->toThrow(AuthorizationException::class);
    $grant->authorizedUsers()->attach($manager);
    expect(fn () => app(HaptHandoffService::class)->configure($manager, $version->id, $settings))->toThrow(ValidationException::class);
    Livewire::actingAs($owner)->test('pages::processing.hapt.start')->call('configure')->assertForbidden();
});
