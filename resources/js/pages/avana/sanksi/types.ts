/**
 * Shared types for the AvanaHR sanksi (attendance penalty) module pages.
 * These mirror the `AttendancePenaltyController` payloads (`index`, `create`).
 */

import type { PaginationMeta } from '../employees/types';

export type { FlashProps, PaginationMeta } from '../employees/types';

/** Compact employee option backing the manual penalty form. */
export interface EmployeeOption {
    id: number;
    name: string;
    employee_number: string;
}

/** Employee summary embedded in a penalty row. */
export interface PenaltyEmployee {
    name: string;
    employee_number: string;
    initials: string;
    avatar_color: string;
}

/** A single attendance penalty row as serialized by the controller. */
export interface PenaltyRow {
    id: number;
    employee: PenaltyEmployee | null;
    date: string;
    date_raw: string;
    violation_type: string;
    penalty_type: string;
    amount: number;
    notes: string | null;
    status: string;
}

/** Active filter state echoed back from the controller. */
export interface SanksiFilters {
    search?: string;
    violation_type?: string;
    per_page?: string;
}

/**
 * One tier of the tenant's late-penalty table: a minute band and its fine.
 * `max_minutes` null is the last, open-ended tier.
 */
export interface PenaltyRule {
    id: number;
    min_minutes: number;
    max_minutes: number | null;
    penalty_type: string;
    amount: number;
    is_active: boolean;
}

/** How a Denda Alpa band charges: per Alpa day, once for the period, or proportionally from basic wage. */
export type AbsenceFineMode = 'per_day' | 'per_period' | 'proportional';

/**
 * One band of the tenant's Alpa fine table, matched against the Alpa days in
 * an employee's payroll period. No employees = applies to everyone.
 */
export interface AbsenceRule {
    id: number;
    min_days: number;
    max_days: number | null;
    mode: AbsenceFineMode;
    amount: number;
    replaces_proration: boolean;
    is_active: boolean;
    employees: { id: number; name: string; employee_number: string | null }[];
}

/** Indonesian labels for the Denda Alpa charging modes. */
export const ABSENCE_MODE_LABELS: Record<AbsenceFineMode, string> = {
    per_day: 'Per hari Alpa',
    per_period: 'Sekali per periode',
    proportional: 'Proporsional gaji pokok',
};

/** Props for the sanksi list page (`index.tsx`). */
export interface SanksiIndexProps {
    penalties: {
        data: PenaltyRow[];
        meta: PaginationMeta;
    };
    employees: EmployeeOption[];
    rules: PenaltyRule[];
    /** Late minutes no tier covers, e.g. the 31st minute between 11–30 and 31–59. */
    rule_gaps: { from: number; to: number }[];
    absence_rules: AbsenceRule[];
    /** Alpa day counts no general band covers, e.g. 2–3 between "1 hari" and "4 ke atas". */
    absence_rule_gaps: { from: number; to: number }[];
    /** Whether the Super Admin turned on automatic Alpa for this tenant. */
    auto_alpa_enabled: boolean;
    filters: SanksiFilters;
}

/** Props for the sanksi create page (`create.tsx`). */
export interface SanksiCreateProps {
    employees: EmployeeOption[];
}

/** Flat payload backing the manual "Tambah Sanksi" form. */
export interface PenaltyFormData {
    employee_id: string;
    date: string;
    violation_type: string;
    penalty_type: string;
    amount: string;
    notes: string;
}

/** Empty defaults for the create form. */
export const emptyPenaltyForm: PenaltyFormData = {
    employee_id: '',
    date: '',
    violation_type: 'late',
    penalty_type: 'warning',
    amount: '',
    notes: '',
};

/** Indonesian labels for the violation enum. */
export const VIOLATION_LABELS: Record<string, string> = {
    late: 'Terlambat',
    absent: 'Alpa',
    incomplete: 'Belum Lengkap',
    early_leave: 'Pulang Cepat',
};

/** Selectable violation type enum options. */
export const violationOptions = Object.entries(VIOLATION_LABELS).map(
    ([value, label]) => ({ value, label }),
);
