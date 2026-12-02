export type Category = 'pendapatan' | 'potongan' | 'pajak' | 'bpjs';
export type CalcType =
    | 'jumlah_tetap'
    | 'per_hari'
    | 'per_jam'
    | 'per_hari_alpa'
    | 'per_hari_tepat_waktu'
    | 'persentase'
    | 'rumus';

export interface Option {
    id: number;
    name: string;
}

export type TierRateMode = 'per_day' | 'per_month';

export interface ComponentTier {
    min_days: number;
    max_days: number | null;
    amount: number;
}

export interface ComponentValue {
    id: number;
    kategori: string | null;
    employment_status: string | null;
    position: string | null;
    job_level: string | null;
    branch: string | null;
    value: number;
    note: string | null;
}

export interface Component {
    id: number;
    code: string | null;
    name: string;
    group: string;
    category: Category;
    calc_type: CalcType;
    is_taxable: boolean;
    /** Counts toward the BPJS contribution base. */
    is_bpjs_base: boolean;
    show_on_slip: boolean;
    calc_basis: string;
    period_basis: string | null;
    formula: string | null;
    basis_type: string | null;
    basis_value: number | null;
    basis_min: number | null;
    basis_max: number | null;
    basis_cut_off_day: number | null;
    payroll_formula_id: number | null;
    /** Which component a Persentase component is a percentage of. */
    percentage_of_component_id: number | null;
    /** Its name for display; 'Gaji Pokok' when nothing was picked. */
    percentage_of: string | null;
    values: ComponentValue[];
    /** Rate bands of a Per Hari Tepat Waktu component, lowest first. */
    tiers: ComponentTier[];
    /** A band's figure per counted day, or as the month's sum. */
    tier_rate_mode: TierRateMode;
    /** Whether a late day counts toward the bands. */
    tier_counts_late: boolean;
    /** Whether a day needs a rostered shift to count. */
    tier_requires_shift: boolean;
    status: string;
}

export interface FormulaItem {
    id: number;
    tipe: string;
    component: string | null;
    component_id: number | null;
    operator: string;
    nilai: number;
    prorate: boolean;
}

export interface Formula {
    id: number;
    name: string;
    note: string | null;
    is_active: boolean;
    items: FormulaItem[];
}

export interface TaxBpjsRow {
    id: number;
    code: string;
    name: string;
    category: Category;
    is_active: boolean;
}

export interface Kpis {
    pendapatan: number;
    pendapatan_active: number;
    potongan: number;
    potongan_active: number;
    pajak_bpjs: number;
}
