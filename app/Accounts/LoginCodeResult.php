<?php

namespace App\Accounts;

/** Kyle, 2026-12-14: what LoginCodes::verify found. */
enum LoginCodeResult: string
{
    case Valid = 'valid';
    /** Wrong code; the code still works for its remaining attempts. */
    case Wrong = 'wrong';
    /** The last allowed wrong attempt: the code no longer works. */
    case Locked = 'locked';
    /** No usable code (none sent, used, replaced, locked or expired). */
    case None = 'none';
}
