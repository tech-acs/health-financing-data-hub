<?php

use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('a user collects and inspects original source material without a round or grant', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $contents = "provider,name\r\n1,Clinic A\r\n";
    $this->actingAs($user);

    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'Health facility register')
        ->set('seriesName', 'Provider register')
        ->set('coverage', '2026')
        ->set('provenanceUri', 'https://example.test/register')
        ->set('file', UploadedFile::fake()->createWithContent('providers.csv', $contents))
        ->call('save')
        ->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    $this->get(route('warehouse.datasets.show', $version))->assertSee('Provider register')->assertSee(hash('sha256', $contents));
    $this->get(route('warehouse.datasets.download', $version))->assertSuccessful()->assertDownload('providers.csv');
    expect(Storage::disk('local')->get($version->file_path))->toBe($contents);
});

test('original collections are private to their collector', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $collector = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $other = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $this->get(route('warehouse.datasets.index'))->assertRedirect();
    $this->actingAs($collector);
    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'Private register')
        ->set('seriesName', 'Private dataset')
        ->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "header\nvalue\n"))
        ->call('save')->assertHasNoErrors();
    $version = WarehouseDatasetVersion::query()->sole();

    $this->actingAs($other)->get(route('warehouse.datasets.show', $version))->assertForbidden();
    $this->get(route('warehouse.datasets.download', $version))->assertForbidden();
    $this->get(route('warehouse.datasets.index'))->assertDontSee('Private dataset');
});

test('unsafe and empty uploads produce an error without collecting a dataset', function (string $name, string $content) {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $this->actingAs(User::factory()->create(['country_code' => config('health_financing.instance.country_code')]));

    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'Source')
        ->set('seriesName', 'Dataset')
        ->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent($name, $content))
        ->call('save')->assertHasErrors(['file']);
    expect(WarehouseDatasetVersion::query()->count())->toBe(0);
})->with([
    'empty file' => ['empty.csv', ''],
    'unsupported type' => ['script.php', '<?php echo 1;'],
    'malformed json' => ['broken.json', '{"incomplete":'],
    'non-spreadsheet zip' => ['broken.xlsx', "PK\x05\x06".str_repeat("\x00", 18)],
]);

test('private collections belonging to others do not hide a managers own dataset', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $manager = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $manager->assignRole('administrator');
    $other = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $this->actingAs($manager);
    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'My source')
        ->set('seriesName', 'My dataset')
        ->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('file.csv', "a\n1\n"))
        ->call('save')->assertHasNoErrors();
    $version = WarehouseDatasetVersion::query()->sole();
    for ($number = 2; $number <= 102; $number++) {
        $copy = $version->replicate();
        $copy->collected_by_user_id = $other->id;
        $copy->version_number = $number;
        $copy->save();
    }

    $this->get(route('warehouse.datasets.index'))->assertSuccessful()->assertSee('My dataset');
});
