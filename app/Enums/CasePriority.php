<?php

namespace App\Enums;

/**
 * cases.priority (Kyle, 2026-12-08): how urgent an application is. Set by the
 * CMO's Office only (case.set_priority); vendors never see it. Replaces the
 * vendor's own Need Classification. The tone is a daisyUI semantic colour.
 */
enum CasePriority: string
{
    case CRITICAL = 'CRITICAL';
    case ESSENTIAL = 'ESSENTIAL'; // Kyle, 2026-12-10: Critical, Essential, Vital, in this order
    case VITAL = 'VITAL';

    public function label(): string
    {
        return match ($this) {
            self::CRITICAL => 'Critical',
            self::VITAL => 'Vital',
            self::ESSENTIAL => 'Essential',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::CRITICAL => 'error',
            self::VITAL => 'warning',
            self::ESSENTIAL => 'info',
        };
    }

    /** @return array{value: string, label: string, tone: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label(), 'tone' => $this->tone()];
    }
}
