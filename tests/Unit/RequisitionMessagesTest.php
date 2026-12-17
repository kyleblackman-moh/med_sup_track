<?php

use App\Models\ProcurementType;
use App\Submissions\ProcurementTypeProfile;
use App\Submissions\RequisitionMessages;
use App\Submissions\RequisitionRules;

// 2026-12-16: a field type with no messages broke every save and submit.
it('has messages for every field of every request type', function (string $code) {
    $type = (new ProcurementType)->forceFill(['code' => $code]);
    $messages = RequisitionMessages::for($type);

    foreach (array_keys(RequisitionRules::requisitionFields($code)) as $field) {
        expect($messages)->toHaveKey("requisition.{$field}.required");
    }
})->with(fn () => array_values(array_filter((new ReflectionClass(ProcurementTypeProfile::class))->getConstants(), is_string(...))));
