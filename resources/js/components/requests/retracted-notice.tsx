import { TriangleAlert } from 'lucide-react';

/** Kyle, 2026-12-04: shown on the edit page of a retracted application (the server's `retracted` flag). */
export function RetractedNotice() {
    return (
        <div role="status" className="alert alert-warning alert-soft text-sm">
            <TriangleAlert className="size-5 shrink-0" aria-hidden="true" />
            <span>This application is retracted. Edit what needs changing, then re-submit.</span>
        </div>
    );
}
