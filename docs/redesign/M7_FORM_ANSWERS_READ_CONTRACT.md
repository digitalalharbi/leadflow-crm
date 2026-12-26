# Form answers: the read shape for M4 «form quality»

One row per answered question, in `custom_field_values` (workspace-scoped by `tenant_id`; the model's global scope applies).

| Column | Meaning | Absent means |
|---|---|---|
| `lead_id` | the customer | never absent |
| `custom_field_id` -> `custom_fields.key/label/type` | the question as the workspace now defines it | never absent |
| `question` | the wording the customer saw at capture (survives a later rename) | null: an answer from before this column; show «—», do not guess from the field |
| `value` | the answer, text | no row at all: an unanswered question has NO row (blank answers are never stored) |
| `form_ref` | the form's own id: our form's uuid, or the ad platform's form id | null: typed in by hand or imported without a form |
| `form_version_id` -> `landing_form_versions` | the frozen version of OUR form the customer saw | null: platform form, or answer from before this column |

Reading rules for M4:
- Answered count for a question on a form = rows with that `form_ref` (or `leads.landing_form_id` for older rows) and `custom_field_id`; the base for a rate is the unique leads of that form in the period (`leads.merged_into_id is null`), as `FormAnswerAnalytics` already does.
- A question nobody answered is "0 answered of N", the rate is a number; a form with no leads has rate `null` and shows «—», never 0.
- Group by `form_version_id` to compare versions of one form; rows with null version are their own group («—»), not merged into a version.
- Never read free-text values into a list (`FormAnswerAnalytics::MAX_CHOICES`).
- Another workspace's rows are invisible; `FormAnswerStructureTest::test_another_workspace_reads_none_of_the_answers` proves it.

Written by `LeadIngestionService::storeCustomFields` for every source (our forms through `LandingSubmission`, ad-platform forms, webhooks, sheets).
Additive migration `2027_01_03_100000`, nullable, no backfill of earlier answers.

`leads.product_id` is a text identifier from the source; there is no products table (technical decision, owner-delegated): nothing joins on it.

## Reading by version (implemented)
`FormAnswerAnalytics::byVersion(LandingForm, from, to)` returns `versions[]` (id, version, leads = customers who submitted through it in the period, questions[] with key, question, answered, rate) and `unversioned[]` (answers with no recorded version, never merged into a version). A version nobody used has `leads: 0`, no questions, and no rate; a rate with no base is null («—»), never 0. Proof: `FormAnswerStructureTest::test_answers_are_grouped_by_version_without_mixing_two_and_the_absent_is_null`.
