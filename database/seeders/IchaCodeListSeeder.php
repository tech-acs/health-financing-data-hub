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
                'framework_role' => 'CORE', 'classification_group' => 'CORE', 'sort_order' => 10,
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
                ], 'SHA 2011 ICHA-HC'),
            ],
            [
                'dimension' => 'HP', 'version' => 'SHA-2011', 'title' => 'Health care providers',
                'framework_role' => 'CORE', 'classification_group' => 'CORE', 'sort_order' => 20,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'codes' => $this->codes([
                    ['HP.1', 'Hospitals'], ['HP.1.1', 'General hospitals'], ['HP.1.2', 'Mental health hospitals'], ['HP.1.3', 'Specialised hospitals'],
                    ['HP.2', 'Residential long-term care facilities'], ['HP.2.1', 'Long-term nursing care facilities'], ['HP.2.2', 'Mental health and substance abuse facilities'], ['HP.2.9', 'Other residential long-term care facilities'],
                    ['HP.3', 'Providers of ambulatory health care'], ['HP.3.1', 'Medical practices'], ['HP.3.2', 'Dental practices'], ['HP.3.3', 'Other health care practitioners'], ['HP.3.4', 'Ambulatory health care centres'], ['HP.3.5', 'Providers of home health care services'],
                    ['HP.4', 'Providers of ancillary services'], ['HP.4.1', 'Providers of patient transportation and emergency rescue'], ['HP.4.2', 'Medical and diagnostic laboratories'], ['HP.4.9', 'Other providers of ancillary services'],
                    ['HP.5', 'Retailers and other providers of medical goods'], ['HP.5.1', 'Pharmacies'], ['HP.5.2', 'Retail sellers and other suppliers of durable medical goods'], ['HP.5.9', 'Other sellers and suppliers of pharmaceuticals and medical goods'],
                    ['HP.6', 'Providers of preventive care'], ['HP.7', 'Providers of health care system administration and financing'], ['HP.8', 'Rest of the economy'], ['HP.9', 'Rest of the world'],
                ], 'SHA 2011 ICHA-HP'),
            ],
            [
                'dimension' => 'HF', 'version' => 'SHA-2011', 'title' => 'Health care financing schemes',
                'framework_role' => 'CORE', 'classification_group' => 'CORE', 'sort_order' => 30,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'codes' => $this->codes([
                    ['HF.1', 'Governmental schemes and compulsory contributory health financing schemes'], ['HF.1.1', 'Governmental schemes'],
                    ['HF.1.2', 'Compulsory contributory health insurance schemes'], ['HF.1.3', 'Compulsory Medical Savings Accounts (CMSA)'],
                    ['HF.2', 'Voluntary health care payment schemes'], ['HF.2.1', 'Voluntary health insurance schemes'], ['HF.2.2', 'NPISHs financing schemes'], ['HF.2.3', 'Enterprises financing schemes'],
                    ['HF.3', 'Household out-of-pocket payment'], ['HF.3.1', 'Out-of-pocket excluding cost sharing'], ['HF.3.2', 'Cost sharing with third-party payers'],
                    ['HF.4', 'Rest of the world financing schemes (non-resident)'], ['HF.4.1', 'Compulsory schemes (non-resident)'], ['HF.4.2', 'Voluntary schemes (non-resident)'],
                ], 'SHA 2011 ICHA-HF'),
            ],
            [
                'dimension' => 'FS', 'version' => 'SHA-2011', 'title' => 'Revenues of financing schemes',
                'framework_role' => 'EXTENDED', 'classification_group' => 'REVENUE', 'sort_order' => 40,
                'source_name' => 'WHO, OECD and Eurostat', 'source_uri' => $workbook, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(),
                'notes' => 'FS branch imported from the WHO ICHA SHA 2011 workbook. FS.RI is a separate memorandum branch and is not part of this source-of-funding list.',
                'codes' => $this->codes([
                    ['FS.1', 'Transfers from government domestic revenue (allocated to health purposes)'], ['FS.1.1', 'Internal transfers and grants'],
                    ['FS.1.2', 'Transfers by government on behalf of specific groups'], ['FS.1.3', 'Subsidies'], ['FS.1.4', 'Other transfers from government domestic revenue'],
                    ['FS.2', 'Transfers distributed by government from foreign origin'], ['FS.3', 'Social insurance contributions'],
                    ['FS.3.1', 'Social insurance contributions from employees'], ['FS.3.2', 'Social insurance contributions from employers'],
                    ['FS.3.3', 'Social insurance contributions from self-employed'], ['FS.3.4', 'Other social insurance contributions'],
                    ['FS.4', 'Compulsory prepayment (other than FS.3)'], ['FS.4.1', 'Compulsory prepayment from individuals/households'],
                    ['FS.4.2', 'Compulsory prepayment from employers'], ['FS.4.3', 'Other compulsory prepaid revenues'], ['FS.5', 'Voluntary prepayment'],
                    ['FS.5.1', 'Voluntary prepayment from individuals/households'], ['FS.5.2', 'Voluntary prepayment from employers'],
                    ['FS.5.3', 'Other voluntary prepaid revenues'], ['FS.6', 'Other domestic revenues n.e.c.'], ['FS.6.1', 'Other revenues from households n.e.c.'],
                    ['FS.6.2', 'Other revenues from corporations n.e.c.'], ['FS.6.3', 'Other revenues from NPISH n.e.c.'], ['FS.7', 'Direct foreign transfers'],
                    ['FS.7.1', 'Direct foreign financial transfers'], ['FS.7.1.1', 'Direct bilateral financial transfers'],
                    ['FS.7.1.2', 'Direct multilateral financial transfers'], ['FS.7.1.3', 'Other direct foreign financial transfers'],
                    ['FS.7.2', 'Direct foreign aid in kind'], ['FS.7.2.1', 'Direct foreign aid in goods'],
                    ['FS.7.2.1.1', 'Direct bilateral aid in goods'], ['FS.7.2.1.2', 'Direct multilateral aid in goods'],
                    ['FS.7.2.1.3', 'Other direct foreign aid in goods'], ['FS.7.2.2', 'Direct foreign aid in kind: services (including TA)'],
                    ['FS.7.3', 'Other direct foreign transfers (n.e.c.)'],
                ], 'SHA 2011 Table 8.2'),
            ],
            [
                'dimension' => 'FA', 'version' => 'SHA-2011', 'title' => 'Financing agents',
                'framework_role' => 'EXTENDED', 'classification_group' => 'FINANCING_AGENT', 'sort_order' => 50,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Classification of Financing Agents from SHA 2011 Annex D, Table D.1.1.',
                'codes' => $this->codes([
                    ['FA.1', 'General government'], ['FA.1.1', 'Central government'], ['FA.1.1.1', 'Ministry of Health'],
                    ['FA.1.1.2', 'Other ministries and public units (belonging to central government)'], ['FA.1.1.3', 'National Health Service Agency'],
                    ['FA.1.1.4', 'National Health Insurance Agency'], ['FA.1.2', 'State/Regional/Local government'], ['FA.1.3', 'Social security agency'],
                    ['FA.1.3.1', 'Social Health Insurance Agency'], ['FA.1.3.2', 'Other social security agency'], ['FA.1.9', 'All other general government units'],
                    ['FA.2', 'Insurance corporations'], ['FA.2.1', 'Commercial insurance companies'], ['FA.2.2', 'Mutual and other non-profit insurance organisations'],
                    ['FA.3', 'Corporations (other than insurance corporations)'], ['FA.3.1', 'Health management and provider corporations'],
                    ['FA.3.2', 'Corporations (other than providers of health services)'], ['FA.4', 'Non-profit institutions serving households (NPISH)'],
                    ['FA.5', 'Households'], ['FA.6', 'Rest of the world'], ['FA.6.1', 'International organisations'], ['FA.6.2', 'Foreign governments'],
                    ['FA.6.3', 'Other foreign entities'],
                ], 'SHA 2011 Annex D, Table D.1.1'),
            ],
            [
                'dimension' => 'FP', 'version' => 'SHA-2011', 'title' => 'Factors of health care provision',
                'framework_role' => 'EXTENDED', 'classification_group' => 'FACTOR_PROVISION', 'sort_order' => 60,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Tables 9.1 and 9.2 of SHA 2011.',
                'codes' => $this->codes([
                    ['FP.1', 'Compensation of employees'], ['FP.1.1', 'Wages and salaries'], ['FP.1.2', 'Social contributions'],
                    ['FP.1.3', 'All other costs related to employees'], ['FP.2', 'Self-employed professional remuneration'], ['FP.3', 'Materials and services used'],
                    ['FP.3.1', 'Health care services'], ['FP.3.2', 'Health care goods'], ['FP.3.2.1', 'Pharmaceuticals'], ['FP.3.2.2', 'Other health care goods'],
                    ['FP.3.3', 'Non-health care services'], ['FP.3.4', 'Non-health care goods'], ['FP.3.4.1', 'Energy'], ['FP.3.4.2', 'Water'],
                    ['FP.3.4.3', 'All other non-health care goods'], ['FP.4', 'Consumption of fixed capital'], ['FP.5', 'Other items of spending on inputs'],
                    ['FP.5.1', 'Taxes'], ['FP.5.2', 'Other items of spending'],
                ], 'SHA 2011 Tables 9.1 and 9.2'),
            ],
            [
                'dimension' => 'AGE', 'version' => 'SHA-2011-5Y', 'title' => 'Beneficiary age group',
                'framework_role' => 'EXTENDED', 'classification_group' => 'BENEFICIARY_CHARACTERISTICS', 'sort_order' => 70,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Five-year international reporting groups recommended in SHA 2011 Chapter 10, with age zero separated.',
                'codes' => $this->codes($this->ageGroups(), 'SHA 2011 Chapter 10'),
            ],
            [
                'dimension' => 'SEX', 'version' => 'SHA-2011', 'title' => 'Beneficiary sex',
                'framework_role' => 'EXTENDED', 'classification_group' => 'BENEFICIARY_CHARACTERISTICS', 'sort_order' => 71,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Sex categories for SHA age-and-sex expenditure reporting; unspecified preserves unavailable source detail.',
                'codes' => $this->codes([['SEX.M', 'Male'], ['SEX.F', 'Female'], ['SEX.U', 'Unspecified']], 'SHA 2011 Chapter 10'),
            ],
            [
                'dimension' => 'SES', 'version' => 'SHA-2011-QUINTILES', 'title' => 'Beneficiary socioeconomic quintile',
                'framework_role' => 'EXTENDED', 'classification_group' => 'BENEFICIARY_CHARACTERISTICS', 'sort_order' => 72,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Relative socioeconomic quintiles recommended for international reporting in SHA 2011 Chapter 10.',
                'codes' => $this->codes([
                    ['SES.Q1', 'Lowest socioeconomic quintile'], ['SES.Q2', 'Second socioeconomic quintile'], ['SES.Q3', 'Middle socioeconomic quintile'],
                    ['SES.Q4', 'Fourth socioeconomic quintile'], ['SES.Q5', 'Highest socioeconomic quintile'], ['SES.U', 'Unspecified socioeconomic group'],
                ], 'SHA 2011 Chapter 10'),
            ],
            [
                'dimension' => 'DIS', 'version' => 'SHA-2011-GBD', 'title' => 'Beneficiary disease or condition (adapted GBD)',
                'framework_role' => 'EXTENDED', 'classification_group' => 'BENEFICIARY_DISEASE', 'sort_order' => 80,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'Adapted Global Burden of Disease categories from SHA 2011 Table 10.1. ICD-10 ranges are retained in source references.',
                'codes' => $this->codes([
                    ['GBD.1', 'Communicable, maternal, perinatal and nutritional conditions', 'A00-B99, G00-G04, N70-N73, J00-J06, J10-J18, J20-J22, H65-H66, O00-O99, P00-P96, E00-E02, E40-E46, E50, D50-D53, D64.9, E51-E64'],
                    ['GBD.1.1', 'Infectious and parasitic diseases', 'A00-B99, G00, G03-G04, N70-N73'],
                    ['GBD.1.2', 'Respiratory infections', 'J00-J06, J10-J18, J20-J22, H65-H66'], ['GBD.1.3', 'Maternal conditions', 'O00-O99'],
                    ['GBD.1.4', 'Perinatal conditions', 'P00-P96'], ['GBD.1.5', 'Nutritional deficiencies', 'E00-E02, E40-E46, E50, D50-D53, D64.9, E51-E64'],
                    ['GBD.1.9', 'All other communicable, maternal, perinatal and nutritional conditions'], ['GBD.2', 'Non-communicable conditions'],
                    ['GBD.2.1', 'Malignant neoplasms', 'C00-C97'], ['GBD.2.2', 'Other neoplasms', 'D00-D48'], ['GBD.2.3', 'Diabetes mellitus', 'E10-E14'],
                    ['GBD.2.4', 'Endocrinal disorders', 'D55-D64 (excluding D64.9), D65-D89, E03-E07, E15-E16, E20-E34, E65-E88'],
                    ['GBD.2.5', 'Neuropsychiatric disorders', 'F01-F99, G06-G98'], ['GBD.2.6', 'Sense organ disorders', 'H00-H61, H68-H93'],
                    ['GBD.2.7', 'Cardiovascular diseases', 'I00-I99'], ['GBD.2.8', 'Respiratory diseases', 'J30-J98'],
                    ['GBD.2.9', 'Digestive diseases', 'K20-K92'], ['GBD.2.10', 'Diseases of the genitourinary system', 'N00-N64, N75-N98'],
                    ['GBD.2.11', 'Skin disorders', 'L00-L98'], ['GBD.2.12', 'Musculoskeletal diseases', 'M00-M99'],
                    ['GBD.2.13', 'Congenital anomalies', 'Q00-Q99'], ['GBD.2.14', 'Oral diseases', 'K00-K14'],
                    ['GBD.2.99', 'All other non-communicable conditions'], ['GBD.3', 'Injuries', 'V01-Y89'],
                    ['GBD.3.1', 'Unintentional', 'V01-X59, Y40-Y86, Y88-Y89'], ['GBD.3.2', 'Intentional', 'X60-Y09, Y35-Y36, Y87.0-Y87.1'],
                    ['GBD.3.9', 'All other injury conditions'],
                    ['GBD.NSK', 'Unspecified abnormal clinical and laboratory findings and other ill-defined conditions and contacts with health services; factors influencing health status and contacts with health services', 'R00-R99, Z00-Z99'],
                ], 'SHA 2011 Table 10.1'),
            ],
            [
                'dimension' => 'DIS', 'version' => 'ICD-10-2004-CHAPTERS', 'title' => 'Beneficiary disease or condition (ICD-10 chapters)',
                'framework_role' => 'EXTENDED', 'classification_group' => 'BENEFICIARY_DISEASE', 'sort_order' => 81,
                'source_name' => 'World Health Organization', 'source_uri' => 'https://icd.who.int/browse10/2004/en', 'source_published_year' => 2004,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'ICD-10 main chapters presented as the SHA 2011 alternative for international expenditure reporting in Table 10.2.',
                'codes' => $this->codes($this->icdChapters(), 'ICD-10 2004 chapters; SHA 2011 Table 10.2'),
            ],
            [
                'dimension' => 'HK', 'version' => 'SHA-2011', 'title' => 'Capital formation and related items',
                'framework_role' => 'EXTENDED', 'classification_group' => 'CAPITAL', 'sort_order' => 90,
                'source_name' => 'OECD, Eurostat and WHO', 'source_uri' => $pdf, 'source_published_year' => 2011,
                'verification_status' => 'VERIFIED', 'verified_at' => now(), 'notes' => 'SHA capital account classification from Chapter 11.',
                'codes' => $this->codes([
                    ['HK.1', 'Gross capital formation'], ['HK.1.1', 'Gross fixed capital formation'], ['HK.1.1.1', 'Infrastructure'],
                    ['HK.1.1.1.1', 'Residential and non-residential buildings'], ['HK.1.1.1.2', 'Other structures'], ['HK.1.1.2', 'Machinery and equipment'],
                    ['HK.1.1.2.1', 'Medical equipment'], ['HK.1.1.2.2', 'Transport equipment'], ['HK.1.1.2.3', 'ICT equipment'],
                    ['HK.1.1.2.4', 'Machinery and equipment n.e.c.'], ['HK.1.1.3', 'Intellectual property products'],
                    ['HK.1.1.3.1', 'Computer software and databases'], ['HK.1.1.3.2', 'Intellectual property products n.e.c.'],
                    ['HK.1.2', 'Changes in inventories'], ['HK.1.3', 'Acquisitions less disposals of valuables'], ['HK.2', 'Non-produced non-financial assets'],
                    ['HK.2.1', 'Land'], ['HK.2.2', 'Other non-produced non-financial assets'],
                ], 'SHA 2011 Chapter 11'),
            ],
        ];
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function ageGroups(): array
    {
        $groups = [['AGE.0', 'Under 1 year'], ['AGE.1-4', '1-4 years']];
        for ($start = 5; $start <= 90; $start += 5) {
            $groups[] = ["AGE.{$start}-".($start + 4), "{$start}-".($start + 4).' years'];
        }
        $groups[] = ['AGE.95+', '95 years and over'];
        $groups[] = ['AGE.U', 'Unspecified age'];

        return $groups;
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function icdChapters(): array
    {
        return [
            ['ICD10.I', 'Certain infectious and parasitic diseases', 'A00-B99'], ['ICD10.II', 'Neoplasms', 'C00-D48'],
            ['ICD10.III', 'Diseases of the blood and blood-forming organs and certain immune disorders', 'D50-D89'],
            ['ICD10.IV', 'Endocrine, nutritional and metabolic diseases', 'E00-E90'], ['ICD10.V', 'Mental and behavioural disorders', 'F00-F99'],
            ['ICD10.VI', 'Diseases of the nervous system', 'G00-G99'], ['ICD10.VII', 'Diseases of the eye and adnexa', 'H00-H59'],
            ['ICD10.VIII', 'Diseases of the ear and mastoid process', 'H60-H95'], ['ICD10.IX', 'Diseases of the circulatory system', 'I00-I99'],
            ['ICD10.X', 'Diseases of the respiratory system', 'J00-J99'], ['ICD10.XI', 'Diseases of the digestive system', 'K00-K93'],
            ['ICD10.XII', 'Diseases of the skin and subcutaneous tissue', 'L00-L99'], ['ICD10.XIII', 'Diseases of the musculoskeletal system and connective tissue', 'M00-M99'],
            ['ICD10.XIV', 'Diseases of the genitourinary system', 'N00-N99'], ['ICD10.XV', 'Pregnancy, childbirth and the puerperium', 'O00-O99'],
            ['ICD10.XVI', 'Certain conditions originating in the perinatal period', 'P00-P96'], ['ICD10.XVII', 'Congenital malformations, deformations and chromosomal abnormalities', 'Q00-Q99'],
            ['ICD10.XVIII', 'Symptoms, signs and abnormal clinical and laboratory findings, not elsewhere classified', 'R00-R99'],
            ['ICD10.XIX', 'Injury, poisoning and certain other consequences of external causes', 'S00-T98'], ['ICD10.XX', 'External causes of morbidity and mortality', 'V01-Y98'],
            ['ICD10.XXI', 'Factors influencing health status and contact with health services', 'Z00-Z99'], ['ICD10.XXII', 'Codes for special purposes', 'U00-U99'],
        ];
    }

    /** @param array<int, array{0: string, 1: string, 2?: string}> $codes */
    private function codes(array $codes, string $sourceReference = 'SHA 2011'): array
    {
        return array_map(function (array $code) use ($sourceReference): array {
            $segments = explode('.', $code[0]);
            $level = max(1, count($segments) - 1);
            $parent = count($segments) > 2 ? implode('.', array_slice($segments, 0, -1)) : null;

            return [
                'code' => $code[0], 'title' => $code[1], 'level' => $level,
                'parent_code' => $parent, 'is_selectable' => true, 'source_reference' => isset($code[2]) ? $sourceReference.'; ICD-10 '.$code[2] : $sourceReference,
            ];
        }, $codes);
    }
}
