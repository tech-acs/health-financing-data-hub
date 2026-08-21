<?php

namespace Database\Seeders;

use App\Models\IchaClassification;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;

class IchaCodeListSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->classifications() as $classificationData) {
            $codes = $classificationData['codes'];
            $attributes = Arr::except($classificationData, 'codes');
            $classification = IchaClassification::query()->updateOrCreate(
                ['dimension' => $attributes['dimension'], 'version' => $attributes['version']],
                $attributes,
            );

            $classification->codes()->whereNotIn('code', array_column($codes, 'code'))->delete();

            foreach ($codes as $code) {
                $classification->codes()->updateOrCreate(['code' => $code['code']], $code);
            }
        }
    }

    /**
     * These are the SHA 2011 classification snapshots used by the cross-walk UI.
     *
     * @return array<int, array<string, mixed>>
     */
    private function classifications(): array
    {
        $pdf = 'https://www.oecd.org/content/dam/oecd/en/publications/reports/2017/03/a-system-of-health-accounts-2011_g1g75c9d/9789264270985-en.pdf';
        $workbook = 'https://cdn.who.int/media/docs/default-source/health-financing/international-classification-of-health-accounts-sha-2011.xlsx';
        $csv = 'https://www.dst.dk/klassifikationsbilag/ddccb7bc-cc9e-407d-9eb6-04c3d1a97e73csv_en';

        return [
            [
                'dimension' => 'HC', 'version' => 'SHA-2011', 'title' => 'Health care functions',
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $csv, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'codes' => $this->codes([
                    ['HC.1', 'Curative care'], ['HC.1.1', 'Inpatient curative care'], ['HC.1.2', 'Day curative care'],
                    ['HC.1.3', 'Outpatient curative care'], ['HC.1.4', 'Home-based curative care'], ['HC.2', 'Rehabilitative care'],
                    ['HC.2.1', 'Inpatient rehabilitative care'], ['HC.2.2', 'Day rehabilitative care'], ['HC.2.3', 'Outpatient rehabilitative care'],
                    ['HC.2.4', 'Home-based rehabilitative care'], ['HC.3', 'Long-term care (health)'], ['HC.3.1', 'Inpatient long-term care (health)'],
                    ['HC.3.2', 'Day long-term care (health)'], ['HC.3.3', 'Outpatient long-term care (health)'], ['HC.3.4', 'Home-based long-term care (health)'],
                    ['HC.4', 'Ancillary services (non-specified by function)'], ['HC.4.1', 'Laboratory services'], ['HC.4.2', 'Imaging services'],
                    ['HC.4.3', 'Patient transportation'], ['HC.5', 'Medical goods (non-specified by function)'], ['HC.5.1', 'Pharmaceuticals and other medical non-durable goods'],
                    ['HC.5.1.1', 'Prescribed medicines'], ['HC.5.1.2', 'Over-the-counter medicines'], ['HC.5.1.3', 'Other medical non-durable goods'],
                    ['HC.5.2', 'Therapeutic appliances and other medical goods'], ['HC.5.2.1', 'Glasses and other vision products'], ['HC.5.2.2', 'Hearing aids'],
                    ['HC.5.2.3', 'Other orthopaedic appliances and prosthetics'], ['HC.5.2.9', 'All other medical durables'], ['HC.6', 'Preventive care'],
                    ['HC.6.1', 'Information, education and counseling programmes'], ['HC.6.2', 'Immunisation programmes'], ['HC.6.3', 'Early disease detection programmes'],
                    ['HC.6.4', 'Healthy condition monitoring programmes'], ['HC.6.5', 'Epidemiological surveillance and risk and disease control programmes'],
                    ['HC.6.6', 'Preparing for disaster and emergency response programmes'], ['HC.7', 'Governance, and health system and financing administration'],
                    ['HC.7.1', 'Governance and health system administration'], ['HC.7.2', 'Administration of health financing'],
                    ['HC.9', 'Other health care services not elsewhere classified'],
                ]),
            ],
            [
                'dimension' => 'HP', 'version' => 'SHA-2011', 'title' => 'Health care providers',
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'codes' => $this->codes([
                    ['HP.1', 'Hospitals'], ['HP.1.1', 'General hospitals'], ['HP.1.2', 'Mental health hospitals'], ['HP.1.3', 'Specialised hospitals'],
                    ['HP.2', 'Residential long-term care facilities'], ['HP.2.1', 'Long-term nursing care facilities'], ['HP.2.2', 'Mental health and substance abuse facilities'], ['HP.2.9', 'Other residential long-term care facilities'],
                    ['HP.3', 'Providers of ambulatory health care'], ['HP.3.1', 'Medical practices'], ['HP.3.2', 'Dental practices'], ['HP.3.3', 'Other health care practitioners'], ['HP.3.4', 'Ambulatory health care centres'], ['HP.3.5', 'Providers of home health care services'],
                    ['HP.4', 'Providers of ancillary services'], ['HP.4.1', 'Providers of patient transportation and emergency rescue'], ['HP.4.2', 'Medical and diagnostic laboratories'], ['HP.4.9', 'Other providers of ancillary services'],
                    ['HP.5', 'Retailers and other providers of medical goods'], ['HP.5.1', 'Pharmacies'], ['HP.5.2', 'Retail sellers and other suppliers of durable medical goods'], ['HP.5.9', 'Other sellers and suppliers of pharmaceuticals and medical goods'],
                    ['HP.6', 'Providers of preventive care'], ['HP.7', 'Providers of health care system administration and financing'], ['HP.8', 'Rest of the economy'], ['HP.9', 'Rest of the world'],
                ]),
            ],
            [
                'dimension' => 'HF', 'version' => 'SHA-2011', 'title' => 'Health care financing schemes',
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'codes' => $this->codes([
                    ['HF.1', 'Governmental schemes and compulsory contributory health financing schemes'], ['HF.1.1', 'Governmental schemes'],
                    ['HF.1.2', 'Compulsory contributory health insurance schemes'], ['HF.1.3', 'Compulsory Medical Savings Accounts (CMSA)'],
                    ['HF.2', 'Voluntary health care payment schemes'], ['HF.2.1', 'Voluntary health insurance schemes'], ['HF.2.2', 'NPISHs financing schemes'], ['HF.2.3', 'Enterprises financing schemes'],
                    ['HF.3', 'Household out-of-pocket payment'], ['HF.3.1', 'Out-of-pocket excluding cost sharing'], ['HF.3.2', 'Cost sharing with third-party payers'],
                    ['HF.4', 'Rest of the world financing schemes (non-resident)'], ['HF.4.1', 'Compulsory schemes (non-resident)'], ['HF.4.2', 'Voluntary schemes (non-resident)'],
                ]),
            ],
            [
                'dimension' => 'FS', 'version' => 'SHA-2011', 'title' => 'Sources of funding',
                'source_name' => 'WHO, OECD and Eurostat', 'source_uri' => $workbook, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'notes' => 'Core FS branch imported from the WHO ICHA SHA 2011 workbook. FS.RI is a separate memorandum branch and is not part of this source-of-funding list.',
                'codes' => $this->codes([
                    ['FS.1', 'Transfers from government domestic revenue (allocated to health purposes)'], ['FS.1.1', 'Internal transfers and grants'],
                    ['FS.1.2', 'Transfers by government on behalf of specific groups'], ['FS.1.3', 'Subsidies'], ['FS.1.4', 'Other transfers from government domestic revenue'],
                    ['FS.2', 'Transfers distributed by government from foreign origin'], ['FS.3', 'Social insurance contributions'],
                    ['FS.3.1', 'Social insurance contributions from employees'], ['FS.3.2', 'Social insurance contributions from employers'],
                    ['FS.3.3', 'Social insurance contributions from self-employed'], ['FS.3.4', 'Other social insurance contributions'],
                    ['FS.4', 'Compulsory prepayment (Other, and unspecified, than FS.3)'], ['FS.4.1', 'Compulsory prepayment from individuals/households'],
                    ['FS.4.2', 'Compulsory prepayment from employers'], ['FS.4.3', 'Other compulsory prepaid revenues'], ['FS.5', 'Voluntary prepayment'],
                    ['FS.5.1', 'Voluntary prepayment from individuals/households'], ['FS.5.2', 'Voluntary prepayment from employers'],
                    ['FS.5.3', 'Other voluntary prepaid revenues'], ['FS.6', 'Other domestic revenues n.e.c.'], ['FS.6.1', 'Other revenues from households n.e.c.'],
                    ['FS.6.2', 'Other revenues from corporations n.e.c.'], ['FS.6.3', 'Other revenues from NPISH n.e.c.'],
                    ['FS.6.nec', 'Unspecified other domestic revenues (n.e.c.)'], ['FS.7', 'Direct foreign transfers'],
                    ['FS.7.1', 'Direct foreign financial transfers'], ['FS.7.1.1', 'Direct bilateral financial transfers'],
                    ['FS.7.1.2', 'Direct multilateral financial transfers'], ['FS.7.1.3', 'Other direct foreign financial transfers'],
                    ['FS.7.2', 'Direct foreign aid in kind'], ['FS.7.2.1', 'Direct foreign aid in goods'],
                    ['FS.7.2.1.1', 'Direct bilateral aid in goods'], ['FS.7.2.1.2', 'Direct multilateral aid in goods'],
                    ['FS.7.2.1.3', 'Other direct foreign aid in goods'], ['FS.7.2.2', 'Direct foreign aid in kind: services (including TA)'],
                    ['FS.7.2.nec', 'Unspecified direct foreign aid in kind (n.e.c.)'], ['FS.7.3', 'Other direct foreign transfers (n.e.c.)'],
                    ['FS.nec', 'Unspecified revenues of health care financing schemes (n.e.c.)'],
                ]),
            ],
        ];
    }

    /** @param array<int, array{0: string, 1: string}> $codes */
    private function codes(array $codes): array
    {
        return array_map(function (array $code): array {
            $parent = str_contains($code[0], '.') ? substr($code[0], 0, strrpos($code[0], '.')) : null;

            return [
                'code' => $code[0], 'title' => $code[1], 'level' => count(explode('.', $code[0])),
                'parent_code' => $parent, 'is_selectable' => true, 'source_reference' => 'SHA 2011',
            ];
        }, $codes);
    }
}
