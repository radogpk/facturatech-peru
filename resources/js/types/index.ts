import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
}

export interface FlashMessages {
    success?: string | null;
    error?: string | null;
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    canRegister?: boolean;
    companySuspension?: { reason: string | null } | null;
    subscriptionNotice?: SubscriptionState | null;
    /** Set while the platform admin views a merchant's account in support mode. */
    support?: { company: string | null; as: string | null; minutes_left: number } | null;
    flash?: FlashMessages;
    [key: string]: unknown;
}

export interface User {
    id: number;
    company_id?: number | null;
    name: string;
    email: string;
    role?: string;
    is_platform_admin?: boolean;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
}

export interface Customer {
    id: number;
    company_id: number;
    doc_type: string;
    doc_number: string;
    name: string;
    address?: string | null;
    phone?: string | null;
    email?: string | null;
}

export interface Item {
    id: number;
    company_id: number;
    type: 'product' | 'service';
    code: string;
    name: string;
    unit_code: 'NIU' | 'ZZ';
    price_pen: number;
    igv_type: '10' | '20' | '30';
    is_detraction_eligible: boolean;
    detraction_code?: string | null;
    is_active: boolean;
}

export type InvoiceItem = {
    id?: number;
    item_id?: number | null;
    unit_code: 'NIU' | 'ZZ';
    description: string;
    quantity: number;
    unit_value?: number;
    unit_price: number;
    igv_type: '10' | '20' | '30';
    igv_amount?: number;
    line_total?: number;
    is_detraction_eligible?: boolean;
    detraction_code?: string | null;
};

export interface Invoice {
    id: number;
    company_id: number;
    customer_id: number;
    quotation_id?: number | null;
    service_order_id?: number | null;
    doc_type: '01' | '03' | '07';
    series: string;
    number: number;
    issue_date: string;
    issued_at?: string;
    currency: string;
    operation_type: string;
    detraction_code?: string | null;
    detraction_percent?: number | null;
    detraction_amount?: number | null;
    detraction_account?: string | null;
    related_invoice_id?: number | null;
    credit_note_reason_code?: string | null;
    credit_note_reason_desc?: string | null;
    subtotal: number;
    igv: number;
    total: number;
    hash_cpe: string;
    cdr_path?: string | null;
    sunat_status: string;
    sunat_env?: 'beta' | 'prod';
    exchange_rate?: number | null;
    payment_method?: 'contado' | 'credito';
    installments?: Installment[] | null;
    sunat_code?: string | null;
    sunat_message?: string | null;
    public_token: string;
    customer?: Customer;
    items?: InvoiceItem[];
    related_invoice?: {
        id?: number;
        doc_type: string;
        series: string;
        number: number;
    } | null;
}

export interface Installment {
    number?: number;
    amount: number;
    due_date: string;
}

export interface InvoicePrefill {
    doc_type: '01' | '03';
    currency?: 'PEN' | 'USD';
    customer_id: number;
    quotation_id?: number | null;
    service_order_id?: number | null;
    items: InvoiceItem[];
}

export interface Quotation {
    id: number;
    company_id: number;
    customer_id: number;
    service_order_id?: number | null;
    code: string;
    valid_until: string;
    currency: string;
    subtotal: number;
    igv: number;
    total: number;
    notes?: string | null;
    status: string;
    public_token: string;
    customer?: Customer;
}

export interface ServiceOrder {
    id: number;
    company_id: number;
    customer_id: number;
    code: string;
    device_type: string;
    brand_model: string;
    serial_number?: string | null;
    problem_description: string;
    diagnosis?: string | null;
    status: 'received' | 'diagnosing' | 'waiting_parts' | 'ready' | 'delivered' | 'cancelled';
    estimated_total: number;
    received_at: string;
    delivered_at?: string | null;
    customer?: Customer;
}

export interface SeriesItem {
    id: number;
    doc_type: string;
    prefix: string;
    current_number: number;
    is_active: boolean;
    can_edit_correlative?: boolean;
}

export interface UbigeoItem {
    code: string;
    departamento: string;
    provincia: string;
    distrito: string;
}

export interface CompanySettings {
    id: number | null;
    ruc: string;
    razon_social: string;
    nombre_comercial?: string | null;
    direccion: string;
    ubigeo: string;
    departamento?: string | null;
    provincia?: string | null;
    distrito?: string | null;
    cta_detraccion?: string | null;
    sunat_sol_user?: string | null;
    has_sol_pass?: boolean;
    sunat_env: 'beta' | 'prod';
    has_cdt: boolean;
    cdt_expires_at?: string | null;
    series: SeriesItem[];
}

/** A Laravel length-aware paginator as Inertia serializes it. */
export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

/** The merchant's paid period with the platform. */
export interface SubscriptionState {
    status: 'none' | 'active' | 'due_soon' | 'expired';
    paid_until: string | null;
    days_left: number | null;
}

/** What the customer still owes on a credit factura (installments minus credit notes minus payments). */
export interface ReceivableState {
    currency: string;
    due_total: number;
    credited: number;
    paid: number;
    outstanding: number;
    overdue: number;
    status: 'paid' | 'overdue' | 'pending';
    next_due_date: string | null;
    next_due_amount: number;
    days_to_next_due: number | null;
    installments: { number: number; due_date: string; amount: number; pending: number; status: 'paid' | 'partial' | 'pending' | 'overdue' }[];
    payments: { id: number; amount: number; paid_at: string; method: string; reference: string | null }[];
}
