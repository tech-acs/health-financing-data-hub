% Health Financing Data Hub
% A practical intelligence layer for better health-financing decisions
% Togo country-team discussion | September 2026

## 1. The proposition

### Make health financing visible, explainable, and usable

The Health Financing Data Hub connects the data that governments already produce so decision-makers can see:

- How health resources are raised, pooled, allocated, and spent
- Who and what those resources reach
- Where financing gaps, inequities, and execution problems sit
- Which results are observed, estimated, adjusted, or unavailable

**The ambition:** turn fragmented administrative and statistical evidence into trusted intelligence for health investment.

**Programme link:** Outcome 3 aims for interoperable health and budget systems that improve evidence-based policy, resource allocation, transparency, and accountability.

![Theory of change](theory-of-change.svg)

*Sources: Health Financing Wiki, `project/outcomes.md`, `project/theory-of-change.md`, and First-Release Product Specification, sections 1-2.*

::: notes
Open with the problem, not the software. The Hub is an intelligence layer, not a replacement for the Ministry of Finance, Ministry of Health, INSEED, HMIS, treasury, or procurement systems.
:::

---

## 2. What the Hub does

### One evidence system for many professional perspectives

- **Finance:** budget, execution, allocation, and fiscal-space questions
- **Health:** programmes, services, providers, populations, and outcomes
- **Statistics:** national accounts, surveys, official classifications, and denominators
- **Government and partners:** equity, resilience, transparency, and value for money

`Finance + Health + Statistics + Procurement + Insurance` → `SHA 2011` → `Decisions`

![Connected systems](systems-ecosystem.svg)

*Design principle: federated interoperability. National platforms remain the systems of origin; the Hub provides common standards, metadata, governed exchange, and analytical views.*

::: notes
Use this slide to make the room inclusive. Every group owns part of the evidence chain. The Hub creates a shared language without taking ownership away from institutions.
:::

---

## 3. How data becomes evidence

### A controlled path from source material to policy insight

1. **Connect** approved files, APIs, and data exchanges.
2. **Preserve** the original payload and identity in immutable staging.
3. **Align** codes to shared facilities, geographies, programmes, and SHA 2011.
4. **Review** mappings, unmatched rows, conflicts, and quality findings.
5. **Reconcile, balance, and publish** versioned, approved account cells.

![Five-layer data flow](data-flow.svg)

**Critical distinction:** identity harmonization moves data safely; statistical harmonization explains what the data means.

*Source: Health Financing Wiki, `system/data-architecture.md`, sections “Five Data Layers” and “Ingestion & Transformation Pipeline”.*

::: notes
Emphasize that staging is the safety point. A new mapping or method can be tested and replayed without changing the original evidence.
:::

---

## 4. Why the evidence can be trusted

### Governance is part of the product, not an afterthought

- **Control entry:** authorization limits who and what can enter the workflow.
- **Preserve evidence:** immutable staging retains the original payload, checksum, identity, and version.
- **Make judgment visible:** mappings, reconciliation gaps, adjustments, and limitations remain reviewable.
- **Control publication:** quality, disclosure, approval, and version gates protect every released number.

### Example of the decision questions the Hub should make easier

![Illustrative financing protection chart](financing-protection.svg)

**Reading the chart:** household out-of-pocket spending is not just a health statistic. It is a financing-protection question that links health policy, household welfare, fiscal space, and equity.

*Illustrative regional evidence, not Togo data or a Hub-produced estimate. Source: WHO GHED / World Bank values reproduced in `references/dashboard-indicator-precedents.md`.*

::: notes
Do not present the chart as a Togo baseline. It demonstrates the kind of evidence a governed scorecard can show, with source, year, method, and limitations attached to each value.
:::

---

## 5. A practical pathway for Togo

### Start with a bounded use case and build outward

`0–30 days: agree the question and use case` → `31–60 days: confirm sources, owners, and rules` → `61–90 days: demonstrate one governed pathway`

Bring together **Finance**, **Health**, **INSEED**, treasury, HMIS, procurement, insurance, universities, and partners.

### Questions for this meeting

- Which financing decision should the first demonstration support?
- Which source can be accessed first through an approved export or API?
- Who owns each classification, denominator, and approval decision?
- What would make the result useful across Finance, Health, Statistics, and government?

**Position for today:** Togo is a co-design and discovery opportunity. Direct source ingestion and country-scoped SHA production should follow confirmed bilateral access, sponsorship, and governance arrangements.

*Sources: Outcome 3, `interoperability/first-90-days.md`, and `references/togo-comparator-evidence.md`.*

::: notes
End by inviting decisions, not by promising a finished Togo deployment. Ask the room to select one policy question, one source, one owner, and one 90-day demonstration.
:::
