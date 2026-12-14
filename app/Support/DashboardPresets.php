<?php

namespace App\Support;

/**
 * Dashboard presets (connected template library T6): ready-made dashboards for a role or a kind of business, built only from
 * metrics the Dot platforms report (config/metrics.php). A preset adds a tile only for a platform the team has connected;
 * the rest are named so the team knows what to connect. Nothing is ever filled in.
 */
final class DashboardPresets
{
    /** The InfoDot processes these dashboards serve (connected template library standard). */
    public const PROCESSES = ['building-a-monthly-performance-dashboard', 'reviewing-the-monthly-management-accounts', 'setting-yearly-goals-and-reviewing-them-monthly'];

    /**
     * @return array<string, array{name: string, for: string, group: string, widgets: list<array{type: string, metric: string}>}>
     */
    public static function all(): array
    {
        return [
            'owner' => [
                'name' => 'Owner overview', 'group' => 'By role',
                'for' => 'Money in and out, what is owed to you, late work and the team, on one screen.',
                'widgets' => [
                    ['type' => 'trend', 'metric' => 'finance.income_mtd_cents'],
                    ['type' => 'kpi', 'metric' => 'finance.expense_mtd_cents'],
                    ['type' => 'kpi', 'metric' => 'finance.receivables_cents'],
                    ['type' => 'kpi', 'metric' => 'tasks.overdue'],
                    ['type' => 'kpi', 'metric' => 'projects.off_track'],
                    ['type' => 'kpi', 'metric' => 'hr.headcount'],
                ],
            ],
            'finance' => [
                'name' => 'Finance', 'group' => 'By role',
                'for' => 'Income, spending and receivables for the month, with what waits for approval.',
                'widgets' => [
                    ['type' => 'trend', 'metric' => 'finance.income_mtd_cents'],
                    ['type' => 'trend', 'metric' => 'finance.expense_mtd_cents'],
                    ['type' => 'kpi', 'metric' => 'finance.receivables_cents'],
                    ['type' => 'kpi', 'metric' => 'finance.pending_approvals'],
                    ['type' => 'kpi', 'metric' => 'finance.open_findings'],
                    ['type' => 'kpi', 'metric' => 'finance.transactions_mtd'],
                ],
            ],
            'operations' => [
                'name' => 'Operations', 'group' => 'By role',
                'for' => 'Projects off track or at risk, late milestones, and the work done and still open.',
                'widgets' => [
                    ['type' => 'kpi', 'metric' => 'projects.active'],
                    ['type' => 'kpi', 'metric' => 'projects.off_track'],
                    ['type' => 'kpi', 'metric' => 'projects.late_milestones'],
                    ['type' => 'kpi', 'metric' => 'tasks.overdue'],
                    ['type' => 'trend', 'metric' => 'tasks.completed_7d'],
                    ['type' => 'kpi', 'metric' => 'tasks.open'],
                ],
            ],
            'people' => [
                'name' => 'People', 'group' => 'By role',
                'for' => 'Headcount, who is away today and the leave requests waiting for you.',
                'widgets' => [
                    ['type' => 'trend', 'metric' => 'hr.headcount'],
                    ['type' => 'kpi', 'metric' => 'hr.on_leave_today'],
                    ['type' => 'kpi', 'metric' => 'hr.pending_leave_requests'],
                ],
            ],
            'online-shop' => [
                'name' => 'Online shop', 'group' => 'By kind of business',
                'for' => 'Orders and sales this week, stock running low, and the month\'s income.',
                'widgets' => [
                    ['type' => 'trend', 'metric' => 'emall.revenue_7d_cents'],
                    ['type' => 'kpi', 'metric' => 'emall.orders_7d'],
                    ['type' => 'kpi', 'metric' => 'emall.low_stock_products'],
                    ['type' => 'kpi', 'metric' => 'finance.income_mtd_cents'],
                ],
            ],
            'training' => [
                'name' => 'Training provider', 'group' => 'By kind of business',
                'for' => 'Sessions booked and completed this week, and how many tutors are active.',
                'widgets' => [
                    ['type' => 'trend', 'metric' => 'tutor.sessions_7d'],
                    ['type' => 'kpi', 'metric' => 'tutor.completed_7d'],
                    ['type' => 'kpi', 'metric' => 'tutor.active_tutors'],
                ],
            ],
            'transport' => [
                'name' => 'Transport', 'group' => 'By kind of business',
                'for' => 'Rides requested, completed and missed this week, drivers online and the rating.',
                'widgets' => [
                    ['type' => 'trend', 'metric' => 'ehail.rides_completed_7d'],
                    ['type' => 'kpi', 'metric' => 'ehail.rides_requested_7d'],
                    ['type' => 'kpi', 'metric' => 'ehail.rides_expired_7d'],
                    ['type' => 'kpi', 'metric' => 'ehail.drivers_online'],
                    ['type' => 'kpi', 'metric' => 'ehail.avg_rating'],
                ],
            ],
        ];
    }

    /** @return array{name: string, for: string, group: string, widgets: list<array{type: string, metric: string}>}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
