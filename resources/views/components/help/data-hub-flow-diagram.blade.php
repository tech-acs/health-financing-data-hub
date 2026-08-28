<figure {{ $attributes->merge(['class' => 'overflow-hidden rounded-panel border border-border bg-surface']) }} aria-labelledby="data-hub-flow-heading" aria-describedby="data-hub-flow-caption">
    <header class="border-b border-border bg-surface-muted px-5 py-4 sm:px-6">
        <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">System map</p>
        <h2 id="data-hub-flow-heading" class="mt-1 text-xl font-semibold text-foreground">Data Hub artifact pipeline</h2>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-muted">Solid arrows move governed artifacts forward. Dashed amber paths show a blocked or review state that must be resolved before the artifact can continue.</p>
    </header>

    <div class="overflow-x-auto p-3 sm:p-5">
        <svg class="hidden h-auto w-full min-w-[1200px] xl:block" viewBox="0 0 1440 1010" role="img" aria-labelledby="data-hub-flow-desktop-title data-hub-flow-desktop-description">
            <title id="data-hub-flow-desktop-title">Data Hub artifact pipeline</title>
            <desc id="data-hub-flow-desktop-description">Source submissions pass intake validation, source selection, ICHA mapping, accounting rounds, reconciliation, indicator calculation, release assembly, disclosure and approval before publication. Approved packages may separately become simulator baselines.</desc>
            <defs>
                <marker id="flow-arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto">
                    <path d="M0 0 8 4 0 8Z" class="fill-primary" />
                </marker>
                <marker id="review-arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto">
                    <path d="M0 0 8 4 0 8Z" class="fill-warning" />
                </marker>
            </defs>

            <rect x="12" y="12" width="1416" height="220" rx="10" class="fill-surface-muted/60 stroke-border" />
            <rect x="12" y="248" width="1416" height="250" rx="10" class="fill-primary-soft/25 stroke-border" />
            <rect x="12" y="514" width="1416" height="250" rx="10" class="fill-surface-muted/60 stroke-border" />
            <rect x="12" y="780" width="1416" height="160" rx="10" class="fill-primary-soft/25 stroke-border" />

            <text x="34" y="42" class="fill-info text-[12px] font-bold uppercase tracking-[0.14em]">Data Ingestion</text>
            <text x="34" y="278" class="fill-primary-strong text-[12px] font-bold uppercase tracking-[0.14em]">Health Accounts Engine</text>
            <text x="34" y="544" class="fill-success text-[12px] font-bold uppercase tracking-[0.14em]">Analytics &amp; Publication</text>
            <text x="34" y="810" class="fill-primary-strong text-[12px] font-bold uppercase tracking-[0.14em]">Simulator — optional and separate</text>

            <g class="fill-none stroke-primary" stroke-width="2" marker-end="url(#flow-arrow)">
                <path d="M174 112H220" />
                <path d="M358 112H402" />
                <path d="M526 112H576" />
                <path d="M738 112H790" />
                <path d="M964 112H1014" />
                <path d="M1136 112H1190" />
                <path d="M1280 150V286H170V328" />
                <path d="M214 374H262" />
                <path d="M430 374H478" />
                <path d="M646 374H694" />
                <path d="M862 374H910" />
                <path d="M1034 374H1080" />
                <path d="M1208 374H1252" />
                <path d="M1320 420V552H127V566" />
                <path d="M220 630H274" />
                <path d="M448 630H500" />
                <path d="M674 630H724" />
                <path d="M848 630H900" />
                <path d="M1024 630H1074" />
                <path d="M1218 630H1260" />
                <path d="M1146 686V792H941V824" />
                <path d="M1038 858H1084" />
                <path d="M1224 858H1266" />
                <path d="M1334 906V914" />
            </g>

            <g class="fill-none stroke-warning" stroke-width="2" stroke-dasharray="7 6" marker-end="url(#review-arrow)">
                <path d="M464 168V194H304V154" />
                <path d="M1144 432V464H997V422" />
                <path d="M962 688V730H587V686" />
            </g>

            <g>
                <rect x="34" y="72" width="140" height="80" rx="7" class="fill-surface stroke-border" stroke-width="1.5" />
                <text x="104" y="98" text-anchor="middle" class="fill-foreground text-[14px] font-semibold">Source systems</text>
                <text x="104" y="120" text-anchor="middle" class="fill-muted text-[11px]">Files · APIs · manual</text>
                <text x="104" y="138" text-anchor="middle" class="fill-muted text-[11px]">country references</text>
            </g>
            <g>
                <rect x="220" y="72" width="138" height="80" rx="7" class="fill-surface stroke-info" stroke-width="1.5" />
                <text x="289" y="98" text-anchor="middle" class="fill-foreground text-[14px] font-semibold">Submission</text>
                <text x="289" y="120" text-anchor="middle" class="fill-muted text-[11px]">Payload + metadata</text>
                <text x="289" y="138" text-anchor="middle" class="fill-muted text-[11px]">authorization grant</text>
            </g>
            <g>
                <path d="M464 58 526 112 464 166 402 112Z" class="fill-surface stroke-warning" stroke-width="1.5" />
                <text x="464" y="106" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Intake</text>
                <text x="464" y="123" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">validation</text>
            </g>
            <g>
                <rect x="576" y="72" width="162" height="80" rx="7" class="fill-surface stroke-info" stroke-width="1.5" />
                <text x="657" y="98" text-anchor="middle" class="fill-foreground text-[14px] font-semibold">STAGED source</text>
                <text x="657" y="120" text-anchor="middle" class="fill-muted text-[11px]">Immutable payload</text>
                <text x="657" y="138" text-anchor="middle" class="fill-muted text-[11px]">checksum + source rows</text>
            </g>
            <g>
                <rect x="402" y="190" width="124" height="28" rx="14" class="fill-surface stroke-warning" stroke-width="1.5" />
                <text x="464" y="209" text-anchor="middle" class="fill-warning text-[11px] font-bold">QUARANTINED</text>
            </g>
            <g>
                <rect x="790" y="66" width="174" height="92" rx="7" class="fill-surface stroke-info" stroke-width="1.5" />
                <text x="877" y="92" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Source-of-record</text>
                <text x="877" y="110" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">decision</text>
                <text x="877" y="132" text-anchor="middle" class="fill-muted text-[11px]">Assess candidates</text>
                <text x="877" y="148" text-anchor="middle" class="fill-muted text-[11px]">DRAFT → REVIEW</text>
            </g>
            <g>
                <path d="M1075 62 1136 112 1075 162 1014 112Z" class="fill-surface stroke-warning" stroke-width="1.5" />
                <text x="1075" y="106" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Approve or</text>
                <text x="1075" y="123" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">block scope</text>
            </g>
            <g>
                <rect x="1190" y="70" width="180" height="84" rx="7" class="fill-primary-soft stroke-primary" stroke-width="1.5" />
                <text x="1280" y="96" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Selected source</text>
                <text x="1280" y="118" text-anchor="middle" class="fill-muted text-[11px]">Corroborating and rejected</text>
                <text x="1280" y="136" text-anchor="middle" class="fill-muted text-[11px]">evidence retained</text>
            </g>

            <g>
                <rect x="34" y="326" width="180" height="96" rx="7" class="fill-surface stroke-primary" stroke-width="1.5" />
                <text x="124" y="352" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">ICHA mapping rules</text>
                <text x="124" y="374" text-anchor="middle" class="fill-muted text-[11px]">Source code → HC · HP</text>
                <text x="124" y="392" text-anchor="middle" class="fill-muted text-[11px]">HF · FS · expenditure type</text>
                <text x="124" y="410" text-anchor="middle" class="fill-muted text-[11px]">DRAFT → APPROVED</text>
            </g>
            <g>
                <rect x="262" y="334" width="168" height="80" rx="7" class="fill-surface stroke-primary" stroke-width="1.5" />
                <text x="346" y="361" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Map source rows</text>
                <text x="346" y="383" text-anchor="middle" class="fill-muted text-[11px]">Mapped · unmatched</text>
                <text x="346" y="401" text-anchor="middle" class="fill-muted text-[11px]">or governed exclusion</text>
            </g>
            <g>
                <rect x="478" y="326" width="168" height="96" rx="7" class="fill-primary-soft stroke-primary" stroke-width="1.5" />
                <text x="562" y="352" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Canonical SHA facts</text>
                <text x="562" y="374" text-anchor="middle" class="fill-muted text-[11px]">Observed value + ICHA</text>
                <text x="562" y="392" text-anchor="middle" class="fill-muted text-[11px]">source and mapping lineage</text>
                <text x="562" y="410" text-anchor="middle" class="fill-muted text-[11px]">unchanged by assembly</text>
            </g>
            <g>
                <rect x="694" y="334" width="168" height="80" rx="7" class="fill-surface stroke-primary" stroke-width="1.5" />
                <text x="778" y="361" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Accounting round</text>
                <text x="778" y="383" text-anchor="middle" class="fill-muted text-[11px]">Declared periods</text>
                <text x="778" y="401" text-anchor="middle" class="fill-muted text-[11px]">selected governed inputs</text>
            </g>
            <g>
                <rect x="910" y="326" width="174" height="96" rx="7" class="fill-surface stroke-primary" stroke-width="1.5" />
                <text x="997" y="352" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">SHA account</text>
                <text x="997" y="374" text-anchor="middle" class="fill-muted text-[11px]">HC × HP × HF × FS</text>
                <text x="997" y="392" text-anchor="middle" class="fill-muted text-[11px]">current / capital</text>
                <text x="997" y="410" text-anchor="middle" class="fill-muted text-[11px]">reported / estimated</text>
            </g>
            <g>
                <path d="M1144 316 1208 374 1144 432 1080 374Z" class="fill-surface stroke-warning" stroke-width="1.5" />
                <text x="1144" y="360" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Reconciliation</text>
                <text x="1144" y="377" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">and quality</text>
                <text x="1144" y="397" text-anchor="middle" class="fill-muted text-[10px]">checks + adjustments</text>
            </g>
            <g>
                <rect x="1252" y="328" width="136" height="92" rx="7" class="fill-primary-soft stroke-success" stroke-width="1.5" />
                <text x="1320" y="354" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Approved</text>
                <text x="1320" y="373" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">account</text>
                <text x="1320" y="397" text-anchor="middle" class="fill-success text-[11px] font-bold">RELEASE-READY</text>
            </g>

            <g>
                <rect x="34" y="566" width="186" height="128" rx="7" class="fill-surface stroke-success" stroke-width="1.5" />
                <text x="127" y="592" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Approved dependencies</text>
                <text x="127" y="616" text-anchor="middle" class="fill-muted text-[11px]">SHA account</text>
                <text x="127" y="636" text-anchor="middle" class="fill-muted text-[11px]">Reference inputs</text>
                <text x="127" y="656" text-anchor="middle" class="fill-muted text-[11px]">Indicator contract</text>
                <text x="127" y="676" text-anchor="middle" class="fill-muted text-[11px]">numerator + denominator</text>
            </g>
            <g>
                <rect x="274" y="582" width="174" height="96" rx="7" class="fill-surface stroke-success" stroke-width="1.5" />
                <text x="361" y="610" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Derived indicators</text>
                <text x="361" y="632" text-anchor="middle" class="fill-muted text-[11px]">Versioned calculation</text>
                <text x="361" y="650" text-anchor="middle" class="fill-muted text-[11px]">quality + limitation rules</text>
                <text x="361" y="668" text-anchor="middle" class="fill-muted text-[11px]">dependency manifest</text>
            </g>
            <g>
                <rect x="500" y="574" width="174" height="112" rx="7" class="fill-primary-soft stroke-success" stroke-width="1.5" />
                <text x="587" y="602" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Release manifest</text>
                <text x="587" y="624" text-anchor="middle" class="fill-muted text-[11px]">Accounts + indicators</text>
                <text x="587" y="642" text-anchor="middle" class="fill-muted text-[11px]">methods + adjustments</text>
                <text x="587" y="660" text-anchor="middle" class="fill-muted text-[11px]">quality + limitations</text>
                <text x="587" y="678" text-anchor="middle" class="fill-muted text-[11px]">complete lineage</text>
            </g>
            <g>
                <rect x="724" y="582" width="124" height="96" rx="7" class="fill-surface stroke-warning" stroke-width="1.5" />
                <text x="786" y="609" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Disclosure</text>
                <text x="786" y="627" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">clearance</text>
                <text x="786" y="649" text-anchor="middle" class="fill-muted text-[10px]">Restricted outputs</text>
                <text x="786" y="665" text-anchor="middle" class="fill-muted text-[10px]">audience-specific</text>
            </g>
            <g>
                <path d="M962 572 1024 630 962 688 900 630Z" class="fill-surface stroke-warning" stroke-width="1.5" />
                <text x="962" y="616" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Package</text>
                <text x="962" y="633" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">approval gate</text>
                <text x="962" y="653" text-anchor="middle" class="fill-muted text-[10px]">DRAFT → REVIEW</text>
            </g>
            <g>
                <rect x="1074" y="574" width="144" height="112" rx="7" class="fill-primary-soft stroke-success" stroke-width="1.5" />
                <text x="1146" y="603" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Approved current</text>
                <text x="1146" y="622" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">package</text>
                <text x="1146" y="647" text-anchor="middle" class="fill-success text-[11px] font-bold">IMMUTABLE</text>
                <text x="1146" y="667" text-anchor="middle" class="fill-muted text-[10px]">supersede / withdraw</text>
            </g>
            <g>
                <rect x="1260" y="582" width="142" height="96" rx="7" class="fill-surface stroke-success" stroke-width="1.5" />
                <text x="1331" y="609" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Release outputs</text>
                <text x="1331" y="632" text-anchor="middle" class="fill-muted text-[11px]">Approved values</text>
                <text x="1331" y="650" text-anchor="middle" class="fill-muted text-[11px]">limitations + lineage</text>
                <text x="1331" y="668" text-anchor="middle" class="fill-muted text-[11px]">governed export</text>
            </g>

            <g>
                <rect x="844" y="824" width="194" height="68" rx="7" class="fill-surface stroke-primary" stroke-width="1.5" />
                <text x="941" y="850" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Pinned approved baseline</text>
                <text x="941" y="871" text-anchor="middle" class="fill-muted text-[11px]">Selected cells + manifest</text>
            </g>
            <g>
                <rect x="1084" y="816" width="140" height="84" rx="7" class="fill-surface stroke-primary" stroke-width="1.5" />
                <text x="1154" y="841" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Scenario bundle</text>
                <text x="1154" y="862" text-anchor="middle" class="fill-muted text-[10px]">Inputs · parameters</text>
                <text x="1154" y="879" text-anchor="middle" class="fill-muted text-[10px]">model · calibration</text>
            </g>
            <g>
                <rect x="1266" y="810" width="136" height="96" rx="7" class="fill-primary-soft stroke-primary" stroke-width="1.5" />
                <text x="1334" y="835" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Async run</text>
                <text x="1334" y="855" text-anchor="middle" class="fill-muted text-[10px]">QUEUED → RUNNING</text>
                <text x="1334" y="875" text-anchor="middle" class="fill-foreground text-[10px] font-semibold">SUCCEEDED · FAILED</text>
                <text x="1334" y="891" text-anchor="middle" class="fill-foreground text-[10px] font-semibold">CANCELLED</text>
            </g>
            <rect x="1038" y="914" width="364" height="20" rx="10" class="fill-surface stroke-primary" />
            <text x="1220" y="928" text-anchor="middle" class="fill-primary-strong text-[10px] font-bold">PRIVATE MODELED / PROJECTED RESULTS — NEVER OBSERVED FACTS OR RELEASE ITEMS</text>

            <rect x="12" y="960" width="1416" height="38" rx="8" class="fill-primary-strong" />
            <text x="720" y="984" text-anchor="middle" class="fill-surface text-[12px] font-semibold tracking-wide">COUNTRY SCOPE · SOURCE GRANTS · ROLE PERMISSIONS · PROVENANCE · INDEPENDENT APPROVAL · AUDIT HISTORY</text>
        </svg>

        <svg class="mx-auto h-auto w-full max-w-md xl:hidden" viewBox="0 0 360 1470" role="img" aria-labelledby="data-hub-flow-mobile-title data-hub-flow-mobile-description">
            <title id="data-hub-flow-mobile-title">Data Hub artifact pipeline</title>
            <desc id="data-hub-flow-mobile-description">A vertical artifact flow from source submission through publication, with quarantine and simulator branches.</desc>
            <defs>
                <marker id="mobile-flow-arrow" markerWidth="7" markerHeight="7" refX="6" refY="3.5" orient="auto"><path d="M0 0 7 3.5 0 7Z" class="fill-primary" /></marker>
                <marker id="mobile-review-arrow" markerWidth="7" markerHeight="7" refX="6" refY="3.5" orient="auto"><path d="M0 0 7 3.5 0 7Z" class="fill-warning" /></marker>
            </defs>

            <g class="fill-none stroke-primary" stroke-width="2" marker-end="url(#mobile-flow-arrow)">
                <path d="M180 94V122" /><path d="M180 206V236" /><path d="M180 300V330" /><path d="M180 394V424" />
                <path d="M180 488V518" /><path d="M180 582V612" /><path d="M180 676V706" /><path d="M180 770V800" />
                <path d="M180 892V914" /><path d="M180 978V1008" /><path d="M180 1072V1102" /><path d="M180 1194V1216" />
                <path d="M180 1280V1310" />
            </g>
            <path d="M116 164H42V245H92" class="fill-none stroke-warning" stroke-width="2" stroke-dasharray="6 5" marker-end="url(#mobile-review-arrow)" />
            <path d="M268 1248H310V1270" class="fill-none stroke-primary" stroke-width="2" marker-end="url(#mobile-flow-arrow)" />

            <text x="20" y="28" class="fill-info text-[11px] font-bold uppercase tracking-wider">Data Ingestion</text>
            <g><rect x="92" y="44" width="176" height="50" rx="7" class="fill-surface stroke-info" /><text x="180" y="66" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Source submission</text><text x="180" y="83" text-anchor="middle" class="fill-muted text-[10px]">Payload + metadata + grant</text></g>
            <g><path d="M180 116 244 164 180 212 116 164Z" class="fill-surface stroke-warning" /><text x="180" y="159" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Intake validation</text><text x="180" y="176" text-anchor="middle" class="fill-muted text-[9px]">pass or quarantine</text></g>
            <g><rect x="10" y="244" width="116" height="42" rx="7" class="fill-surface stroke-warning" /><text x="68" y="270" text-anchor="middle" class="fill-warning text-[10px] font-bold">QUARANTINED</text></g>
            <g><rect x="92" y="236" width="176" height="64" rx="7" class="fill-primary-soft stroke-info" /><text x="180" y="261" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">STAGED source</text><text x="180" y="280" text-anchor="middle" class="fill-muted text-[10px]">Immutable payload + source rows</text></g>
            <g><rect x="92" y="330" width="176" height="64" rx="7" class="fill-surface stroke-info" /><text x="180" y="355" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Source-of-record decision</text><text x="180" y="374" text-anchor="middle" class="fill-muted text-[10px]">selected · corroborating · blocked</text></g>

            <text x="20" y="418" class="fill-primary-strong text-[11px] font-bold uppercase tracking-wider">Health Accounts Engine</text>
            <g><rect x="92" y="424" width="176" height="64" rx="7" class="fill-surface stroke-primary" /><text x="180" y="449" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Approved ICHA mapping</text><text x="180" y="468" text-anchor="middle" class="fill-muted text-[10px]">Map, review, or exclude rows</text></g>
            <g><rect x="92" y="518" width="176" height="64" rx="7" class="fill-primary-soft stroke-primary" /><text x="180" y="543" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Canonical SHA facts</text><text x="180" y="562" text-anchor="middle" class="fill-muted text-[10px]">Observed values + full lineage</text></g>
            <g><rect x="92" y="612" width="176" height="64" rx="7" class="fill-surface stroke-primary" /><text x="180" y="637" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Accounting round</text><text x="180" y="656" text-anchor="middle" class="fill-muted text-[10px]">Periods + selected inputs</text></g>
            <g><rect x="92" y="706" width="176" height="64" rx="7" class="fill-surface stroke-primary" /><text x="180" y="731" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">SHA account</text><text x="180" y="750" text-anchor="middle" class="fill-muted text-[10px]">HC × HP × HF × FS</text></g>
            <g><path d="M180 792 244 842 180 892 116 842Z" class="fill-surface stroke-warning" /><text x="180" y="837" text-anchor="middle" class="fill-foreground text-[11px] font-semibold">Reconciliation and quality</text><text x="180" y="854" text-anchor="middle" class="fill-muted text-[9px]">resolve before approval</text></g>

            <text x="20" y="908" class="fill-success text-[11px] font-bold uppercase tracking-wider">Analytics &amp; Publication</text>
            <g><rect x="92" y="914" width="176" height="64" rx="7" class="fill-surface stroke-success" /><text x="180" y="939" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Derived indicators</text><text x="180" y="958" text-anchor="middle" class="fill-muted text-[10px]">Approved dependencies only</text></g>
            <g><rect x="92" y="1008" width="176" height="64" rx="7" class="fill-primary-soft stroke-success" /><text x="180" y="1033" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Release manifest</text><text x="180" y="1052" text-anchor="middle" class="fill-muted text-[10px]">Methods + limits + lineage</text></g>
            <g><path d="M180 1094 244 1144 180 1194 116 1144Z" class="fill-surface stroke-warning" /><text x="180" y="1139" text-anchor="middle" class="fill-foreground text-[11px] font-semibold">Disclosure + approval</text><text x="180" y="1156" text-anchor="middle" class="fill-muted text-[9px]">return or approve package</text></g>
            <g><rect x="92" y="1216" width="176" height="64" rx="7" class="fill-primary-soft stroke-success" /><text x="180" y="1241" text-anchor="middle" class="fill-foreground text-[12px] font-semibold">Approved current package</text><text x="180" y="1260" text-anchor="middle" class="fill-muted text-[10px]">Immutable release unit</text></g>
            <g><rect x="92" y="1310" width="176" height="64" rx="7" class="fill-surface stroke-success" /><text x="180" y="1335" text-anchor="middle" class="fill-foreground text-[13px] font-semibold">Release outputs</text><text x="180" y="1354" text-anchor="middle" class="fill-muted text-[10px]">Approved export + lineage</text></g>
            <g><rect x="252" y="1270" width="98" height="104" rx="7" class="fill-surface stroke-primary" /><text x="301" y="1294" text-anchor="middle" class="fill-primary-strong text-[10px] font-bold">SIMULATOR</text><text x="301" y="1314" text-anchor="middle" class="fill-foreground text-[10px] font-semibold">Pinned baseline</text><text x="301" y="1332" text-anchor="middle" class="fill-muted text-[9px]">Async run</text><text x="301" y="1350" text-anchor="middle" class="fill-muted text-[9px]">MODELED /</text><text x="301" y="1364" text-anchor="middle" class="fill-muted text-[9px]">PROJECTED</text></g>

            <rect x="10" y="1410" width="340" height="46" rx="8" class="fill-primary-strong" />
            <text x="180" y="1429" text-anchor="middle" class="fill-surface text-[9px] font-semibold">COUNTRY SCOPE · GRANTS · PERMISSIONS · PROVENANCE</text>
            <text x="180" y="1444" text-anchor="middle" class="fill-surface text-[9px] font-semibold">INDEPENDENT APPROVAL · AUDIT HISTORY</text>
        </svg>
    </div>

    <figcaption id="data-hub-flow-caption" class="border-t border-border bg-surface-muted px-5 py-4 text-sm leading-6 text-muted sm:px-6">The publication path ends at an approved current package and its release outputs. The simulator reads a pinned approved package through a separate contract and cannot write modeled results back into observed facts or statistical releases.</figcaption>
</figure>
