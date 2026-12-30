import { Card, CardBody, CardHeader } from '@/Components/ui/Card';
import Badge from '@/Components/ui/Badge';

/**
 * Automatically generated deadline flags (top management view).
 * Rendered only when the backend sends `taskFlags` (MD / HR / Technical Lead);
 * `null` means "not shown for this user".
 */
export default function DeadlineFlags({ flags }: { flags: any[] | null }) {
    if (flags === null || flags === undefined) return null;

    return (
        <Card>
            <CardHeader
                title="Deadline flags — team members needing attention"
                subtitle="Automatically flagged from task deadlines. At risk: 3+ overdue tasks, any task 7+ days overdue, or under 50% on-time completion. Watch: any overdue task or under 75% on-time."
            />
            {flags.length === 0 ? (
                <CardBody>
                    <p className="text-sm font-medium text-green-700">
                        No team members are currently flagged — all task deadlines are on track.
                    </p>
                </CardBody>
            ) : (
                <ul className="divide-y divide-gray-100">
                    {flags.map((f: any) => (
                        <li key={f.employee_id} className="flex flex-wrap items-start justify-between gap-3 px-5 py-4">
                            <div className="min-w-0">
                                <p className="text-sm font-semibold text-gray-900">
                                    {f.name} <span className="font-mono text-xs font-normal text-gray-400">{f.employee_code}</span>
                                </p>
                                <p className="mt-0.5 text-xs text-gray-500">{(f.reasons ?? []).join(' · ')}</p>
                                {(f.overdue_task_titles ?? []).length > 0 && (
                                    <p className="mt-1 text-xs italic text-gray-500">
                                        Overdue: {f.overdue_task_titles.join('; ')}
                                        {f.overdue_tasks > f.overdue_task_titles.length
                                            ? ` +${f.overdue_tasks - f.overdue_task_titles.length} more`
                                            : ''}
                                    </p>
                                )}
                            </div>
                            <div className="shrink-0 text-right">
                                <Badge color={f.level === 'at_risk' ? 'red' : 'amber'}>{f.level_label}</Badge>
                                <p className="mt-1 text-xs text-gray-500">
                                    {f.overdue_tasks} overdue · {f.open_tasks} open
                                    {f.on_time_rate !== null && f.on_time_rate !== undefined ? ` · on-time ${f.on_time_rate}%` : ''}
                                </p>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}
