import { ArrowDownLeft, ArrowRight, ArrowUpRight, CircleDollarSign, WalletCards } from 'lucide-react';
import { officeLink } from './ui/reportPeriod';
import { currentLocale, formatMoney } from './ui/format';

const count = (value) => new Intl.NumberFormat(currentLocale(), { maximumFractionDigits: 1 }).format(value);
const present = (value) => value !== null && value !== undefined;
const amount = (value) => present(value) ? formatMoney(value) : 'Unavailable';

function SummaryCard({ label, value, note, href, icon: Icon, tone = '' }) {
    return <a href={href} className={`phase10-metric business-summary-card ${tone}`}>
        <span className="phase10-metric-icon"><Icon size={17} /></span>
        <div><small>{label}</small><strong>{value}</strong><span>{note}</span></div>
        <ArrowRight size={15} className="business-summary-arrow" aria-hidden="true" />
    </a>;
}

function OverviewPanel({ title, scope, children, className = '', href, action }) {
    return <section className={`phase10-panel business-panel ${className}`}>
        <header><div><h2>{title}</h2>{scope && <span>{scope}</span>}</div>
            {href && <a className="business-panel-link" href={href}>{action}<ArrowRight size={13} aria-hidden="true" /></a>}
        </header>
        {children}
    </section>;
}

function Facts({ items }) {
    return <dl className="business-facts">{items.map(({ label, value, href, tone }) => (
        <div key={label}><dt>{href ? <a href={href}>{label}</a> : label}</dt><dd className={tone}>{value}</dd></div>
    ))}</dl>;
}

const actions = [
    ['pending_orders', 'Orders to confirm', '/orders'],
    ['open_stops', 'Open stops due by today', '/deliveries'],
    ['submitted_collections', 'Payments awaiting review', '/finance/outdoor-collections'],
    ['submitted_expenses', 'Expenses awaiting review', '/finance/expenses'],
    ['submitted_vehicle_records', 'Vehicle records awaiting review', '/vehicle-costs'],
    ['draft_payroll', 'Payroll drafts', '/payroll/drafts'],
    ['unpaid_payroll', 'Approved payroll awaiting payment', '/payroll/drafts'],
];

export function BusinessDashboard({ data, month, canViewOperationsReport = false }) {
    const { finance, period, sales, stock, delivery, people, attention } = data;
    const cash = finance.cash_flow;
    const profitHref = officeLink('/finance/profit-loss', { month });
    const cashHref = officeLink('/finance/books/all', period);
    const salesKpi = officeLink('/dashboards/kpis/sales', { month });
    const deliveryKpi = officeLink('/dashboards/kpis/delivery', { month });
    const stockKpi = officeLink('/dashboards/kpis/stock', { month });
    const openItems = actions.filter(([key]) => attention[key] > 0);
    const needsAttention = openItems.length > 0 || finance.uncosted_records > 0 || stock?.out_of_stock_lines > 0;

    return <>
        <div className="business-summary-grid">
            <SummaryCard label="Net sales" value={amount(finance.net_sales)} note="Invoice sales after returns"
                href={profitHref} icon={CircleDollarSign} tone="accent" />
            <SummaryCard label="Net profit" value={amount(finance.net_profit)}
                note={finance.uncosted_records > 0 ? 'Product costs need review' : present(finance.margin_percent) ? `${count(finance.margin_percent)}% net margin` : 'After product and operating costs'}
                href={profitHref} icon={ArrowUpRight}
                tone={!present(finance.net_profit) ? 'warning' : finance.net_profit < 0 ? 'danger' : 'success'} />
            {cash && <>
                <SummaryCard label="Cash & bank balance" value={amount(cash.balance)} note={`At ${period.date_to}`}
                    href={cashHref} icon={WalletCards} />
                <SummaryCard label="Net cash flow" value={amount(cash.movement)} note="Money in less money out"
                    href={cashHref} icon={ArrowDownLeft} tone={cash.movement < 0 ? 'warning' : ''} />
            </>}
        </div>

        <div className="business-priority-grid">
            <OverviewPanel title="Financial position" scope="Selected period unless marked current">
                <Facts items={[
                    ...(cash ? [
                        { label: 'Money in', value: amount(cash.inflow), href: cashHref },
                        { label: 'Money out', value: amount(cash.outflow), href: cashHref },
                    ] : []),
                    { label: 'Cost of goods sold', value: amount(finance.costs.cogs), href: profitHref },
                    { label: 'Operating costs', value: amount(finance.costs.operating_total), href: profitHref },
                    ...(present(finance.receivable) ? [{ label: 'Customer receivables · current', value: amount(finance.receivable), href: officeLink('/finance/receivables') }] : []),
                    ...(present(finance.payable) ? [{ label: 'Supplier payable · current', value: amount(finance.payable), href: officeLink('/finance/suppliers') }] : []),
                ]} />
            </OverviewPanel>

            <OverviewPanel title="Needs attention" scope={`Current work · ${data.live_as_of}`} className="business-attention">
                {needsAttention ? <ul className="business-actions">
                    {finance.uncosted_records > 0 && <li><a href={profitHref}><span>Missing cost records <small>Selected period</small></span><strong>{count(finance.uncosted_records)}</strong><ArrowRight size={14} aria-hidden="true" /></a></li>}
                    {stock?.out_of_stock_lines > 0 && <li><a href={stockKpi}><span>Stock lines with zero or negative available</span><strong>{count(stock.out_of_stock_lines)}</strong><ArrowRight size={14} aria-hidden="true" /></a></li>}
                    {openItems.map(([key, label, path]) => <li key={key}><a href={officeLink(path)}>
                        <span>{label}</span><strong>{count(attention[key])}</strong><ArrowRight size={14} aria-hidden="true" />
                    </a></li>)}
                </ul> : <p className="phase10-empty">No open items need attention.</p>}
            </OverviewPanel>
        </div>

        <div className="business-operations-grid">
            {sales && <OverviewPanel title="Sales activity" scope="Selected period" href={salesKpi} action="Sales KPI">
                <Facts items={[
                    { label: 'Orders placed', value: count(sales.orders), href: canViewOperationsReport ? officeLink('/reports/operations') : undefined },
                    { label: 'New customers', value: count(sales.new_customers) },
                ]} />
            </OverviewPanel>}
            {delivery && <OverviewPanel title="Delivery" scope="Selected period · planned date" href={deliveryKpi} action="Delivery KPI">
                <Facts items={[
                    { label: 'Stops', value: count(delivery.stops) },
                    { label: 'Delivered in full', value: count(delivery.delivered) },
                    { label: 'Partially delivered', value: count(delivery.partial) },
                    { label: 'Failed stops', value: count(delivery.failed) },
                ]} />
            </OverviewPanel>}
            {stock && <OverviewPanel title="Inventory" scope="Current stock" href={stockKpi} action="Stock KPI">
                <Facts items={[
                    { label: 'Inventory value', value: amount(stock.value), href: officeLink('/stock/overview/value') },
                    { label: 'Low-stock lines', value: count(stock.low_stock_lines) },
                    { label: 'Active warehouses', value: count(stock.warehouses) },
                ]} />
            </OverviewPanel>}
            {people && <OverviewPanel title="People & payroll">
                <Facts items={[
                    ...(present(people.active) ? [{ label: 'Active employees · current', value: count(people.active), href: officeLink('/master/employees') }] : []),
                    ...(present(people.payroll_cost) ? [{ label: 'Approved payroll · selected period', value: amount(people.payroll_cost), href: officeLink('/payroll/drafts') }] : []),
                    ...(present(people.reviews) ? [{ label: 'KPI reviews approved · selected period', value: `${count(people.approved_reviews)} / ${count(people.reviews)}`, href: officeLink('/payroll/kpi-reports') }] : []),
                ]} />
            </OverviewPanel>}
        </div>
    </>;
}
