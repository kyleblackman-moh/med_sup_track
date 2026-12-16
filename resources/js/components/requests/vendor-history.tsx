import { type VendorHistoryEntry } from '@/types/requests';

/**
 * Kyle, 2026-12-16: the vendor's History tab. What the vendor's own
 * organisation did on this request, newest first, in the server's words
 * (VendorHistory: a view on the audit log). The Ministry's actions are not
 * here; Progress shows those as milestones.
 */
export function VendorHistory({ entries }: { entries: VendorHistoryEntry[] }) {
    if (entries.length === 0) {
        return <p className="text-base-content/70 text-sm">Nothing recorded yet.</p>;
    }

    return (
        <section aria-label="History" className="card bg-base-100 border-base-300 min-w-0 border">
            <div className="overflow-x-auto">
                <table className="table-sm table">
                    <thead>
                        <tr>
                            <th scope="col" className="capitalize">
                                When
                            </th>
                            <th scope="col" className="capitalize">
                                Action
                            </th>
                            <th scope="col" className="capitalize">
                                By
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {entries.map((e) => (
                            <tr key={e.id}>
                                <td className="whitespace-nowrap tabular-nums">
                                    <time dateTime={e.at}>{e.at_label}</time>
                                </td>
                                <td>
                                    <span className="font-medium">{e.label}</span>
                                    {e.detail && <span className="text-base-content/70"> – {e.detail}</span>}
                                    {e.count > 1 && <span className="text-base-content/70"> ({e.count} times)</span>}
                                </td>
                                <td>{e.actor}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
