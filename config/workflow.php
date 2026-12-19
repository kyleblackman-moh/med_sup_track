<?php

// Workflow switches (TERMINAL-1).

return [

    // T16, final reject (WITH_PS | RETURNED_TO_CMO -> REJECTED_FINAL).
    // ASSUMPTION (spec Q3 open): the CMO records a final rejection on the PS's
    // instruction. Set to false if the CMO's office answers Q3 differently: the
    // rule then behaves as if it did not exist (hidden and refused).
    'final_reject_enabled' => (bool) env('WORKFLOW_FINAL_REJECT_ENABLED', true),

    // Kyle, 2026-12-10, "until further notice": the short process, Vendor -> CMO -> Vendor.
    // True: T3 (forward for review) is off, T20 (CMO_INTAKE -> LETTER_ISSUED) is on, and the
    // case page walks the CMO through the request. False brings the full process back.
    'cmo_only' => (bool) env('WORKFLOW_CMO_ONLY', true),

];
