# Tender Variation layout and form wording: design

Date: 2026-11-30. Agreed with Kyle in conversation. Source template:
"Tender Variation_Template - Change in Manufacturer/Country of Origin.docx".

## Why

The team fills Tender Variation requests from a Word template. The form must
follow that template's order and capture the same information, so the letter
and the review read the way the team already works. A few wording and layout
fixes across all request types come with it.

## Goals

Part 1, every request type:
1. The previous-request question reads "Was a request previously made in this
   current tender cycle?" (form, messages, review, print).
2. "Existing Approved Arrangement" is renamed "Orders Placed with Awarded
   Suppliers" across the whole application.
3. "Average Monthly Consumption" fits on one line at 100% zoom (the field is
   one width step wider).
4. "Subsequently Approved by MoH" shows only when the previous-request answer
   is Yes, on any type (the always-on rule for Tender Variation goes).
5. A new optional "Additional Notes" section (one text box) on every type,
   just before Documents; shown on review, print and staff views.

Part 2, Tender Variation with "Change of Manufacturer/Country of Origin":
the form shows these sections in this order (Request Type stays first; on a
Yes, Subsequently Approved by MoH follows it):

1. Item: DIN, Item Name, Strength, Dosage Form, Unit, Contract Reference.
2. Orders Placed with Awarded Suppliers: the award rows with Supplier Name,
   Manufacturer, Brand, Qty Awarded, Unit Cost, % Awarded (no Country of
   Origin; the purchase-orders table is not shown).
3. Stock: Location, Qty on Hand, Average Monthly Consumption, Days on Hand
   (no expiry list).
4. Details of Variation Requested: a table (Supplier Name, Correspondence
   Date, Variation Type, Proposed Variation Detail, Effective Date, Applicable
   PO/Order, Remarks) and a "Reason Provided by Supplier" text box.
5. Assessment of the Proposed Variation: a text box with an (i) button that
   opens the template's seven considerations.
6. Technical Evaluation and Recommendation: "NIPDEC's Recommendation" (with
   its info bubble: recommended, not recommended, or subject to conditions,
   with reasons) and "Proposed Conditions / Controls".
7. Approval Sought: read-only, one line per variation row: Item Name, DIN,
   Supplier, Variation (type and proposed detail), Applicable PO/Order,
   Effective Date. Built from sections 1 and 4, never stored.
8. Additional Notes.
9. Documents.

Subsequently Approved by MoH (on a Yes, any type) uses the same table columns
as Details of Variation Requested. It records the earlier request MoH already
approved; section 4 records the new one. It has no Reason box (Claude's call;
Kyle did not ask for one).

Variation Type is a list: Change of Manufacturer, Change of Country of Origin,
Change of Brand, Other. Other asks for a short description.

Required to submit section 4 to 6: at least one variation row (every column
except Remarks), the Reason, the Assessment and the Recommendation.
Conditions and Additional Notes are optional.

## Non-goals

- Change of Price keeps today's form (Kyle: "nothing yet"). So does a Tender
  Variation with no variation kind chosen.
- The non-objection letter is not changed.
- The File Tracking page stays removed.

## Constraints

- CLAUDE.md hard rules: one additive migration, no drops, no cascades, no
  restrictOnDelete, no hard deletes; user text never in audit payloads.
- UI through the daisyUI Blueprint workflow; theme tokens only.
- Section rules stay in RequestSections (visible/optional/errors) so the
  form, review, print and server checks read one source.

## Approach (Claude's call; Kyle described outcomes, not the how)

Considered:
- A. One rows table for both uses: add a `kind` (APPROVED / REQUESTED) and
  the new columns to `case_variation_rows`; one React table component used
  twice. Chosen: one save path, one validator, one component.
- B. A second table for the requested rows. Rejected: two copies of the same
  columns, save code and validation.
- C. Store Approval Sought. Rejected: it would drift from sections 1 and 4.

Migration (additive): on `case_variation_rows` add `kind`, `supplier_name`,
`correspondence_date`, `variation_type_other`, `effective_date`,
`applicable_po`, `remarks`; `variation_type` then holds the list code. On
`case_requisitions` add `variation_reason`, `variation_assessment`,
`variation_recommendation`, `variation_conditions`, `additional_notes`.
Existing rows become kind APPROVED. The old `existing_detail` and
`effective_detail` columns stay; submitted cases that have them show them
read-only in the staff and print views, new entries never use them.

## Left to the builder

Exact field widths, the info pop-up component (Blueprint), text limits
(follow the existing 500 / 2000 patterns), and test placement.
