<?php

namespace Database\Seeders;

use App\Models\DiseaseClassification;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;

class DiseaseClassificationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $attributes = ['dimension' => 'disease', 'version' => 'SHA-DIS-2011', 'title' => 'SHA 2011 disease classification', 'source_name' => 'WHO, OECD and Eurostat', 'source_uri' => 'https://www.who.int/publications/i/item/9789241564021', 'source_published_year' => 2011, 'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Governed disease and condition hierarchy for the DIS axis.'];
        $codes = [
            ['code' => 'DIS.1', 'title' => 'Infectious and parasitic diseases', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.1.3', 'title' => 'Malaria', 'level' => 2, 'parent_code' => 'DIS.1'],
            ['code' => 'DIS.1.4', 'title' => 'HIV/AIDS and other sexually transmitted infections', 'level' => 2, 'parent_code' => 'DIS.1'],
            ['code' => 'DIS.2', 'title' => 'Neoplasms', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.3', 'title' => 'Diseases of the blood and blood-forming organs', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.4', 'title' => 'Endocrine, nutritional and metabolic diseases', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.5', 'title' => 'Mental and behavioural disorders', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.6', 'title' => 'Diseases of the nervous system', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.7', 'title' => 'Diseases of the circulatory system', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.8', 'title' => 'Diseases of the respiratory system', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.9', 'title' => 'Diseases of the digestive system', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.10', 'title' => 'Diseases of the genitourinary system', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.11', 'title' => 'Pregnancy, childbirth and the puerperium', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.12', 'title' => 'Certain conditions originating in the perinatal period', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.13', 'title' => 'Congenital malformations', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.14', 'title' => 'Injury and poisoning', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.15', 'title' => 'Symptoms, signs and abnormal findings', 'level' => 1, 'parent_code' => null],
            ['code' => 'DIS.nec', 'title' => 'Other and unspecified diseases', 'level' => 1, 'parent_code' => null],
        ];
        $classification = DiseaseClassification::query()->updateOrCreate(Arr::only($attributes, ['dimension', 'version']), $attributes);
        $classification->codes()->whereNotIn('code', array_column($codes, 'code'))->delete();
        foreach ($codes as $code) {
            $classification->codes()->updateOrCreate(['code' => $code['code']], [...$code, 'is_selectable' => true, 'source_reference' => 'SHA DIS 2011']);
        }
    }
}
