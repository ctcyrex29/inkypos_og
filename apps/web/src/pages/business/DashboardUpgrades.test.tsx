import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { id, on, serve, startAsManager } from '@/test-utils';

afterEach(() => {
  vi.unstubAllGlobals();
  sessionStorage.clear();
});

const branch = { id: id(10), name: 'Main', code: 'MAIN' };
const methods = [
  { id: id(50), code: 'cash', name: 'Cash', kind: 'cash', currencies: ['USD'], initial_status: 'recorded', requires_reference: false, gives_change: true, active: true, position: 0, version: 1 },
  { id: id(51), code: 'ecocash', name: 'EcoCash', kind: 'mobile_money', currencies: ['USD'], initial_status: 'pending_confirmation', requires_reference: true, gives_change: false, active: true, position: 1, version: 1 },
];
const payment = (n: number, method = 'ecocash', status = 'pending_confirmation') => ({
  id: id(70 + n), method_code: method, method: method === 'cash' ? 'Cash' : 'EcoCash', currency: 'USD', amount_minor: 260, reference: method === 'cash' ? null : 'MP1',
  recorded_status: method === 'cash' ? 'recorded' : 'pending_confirmation', status, confirmation_reference: null,
});
const sale = {
  id: id(60), receipt_number: 'T1-000010', completed_at: '2026-10-21T07:15:00Z', branch: 'Main', register: 'Till 1', device: 'Phone', cashier: 'Rudo',
  customer: null, customer_id: null, table_label: null, order_number: null, currency: 'USD', total_minor: 560, tax_minor: 73, discount_minor: 0,
  line_count: 2, refunded_minor: 0, refund_state: 'none', payments: [payment(0, 'cash', 'recorded'), payment(1)],
};
const detail = {
  ...sale, subtotal_minor: 560, change_minor: 0, shift_id: null, service_type: null, refunds: [],
  lines: [{ id: id(61), product_id: id(20), sku: 'BREAD', name: 'White bread', quantity_milli: 2000, unit_price_minor: 120, discount_minor: 0, tax_code: 'VAT15', tax_rate_bp: 1500, tax_inclusive: true, tax_minor: 31, line_total_minor: 240, options: [], note: null, refunded_quantity_milli: 0 }],
};

describe('sales list', () => {
  it('lists receipts, loads more, finds one by number and opens it', async () => {
    const second = { ...sale, id: id(62), receipt_number: 'T1-000009' };
    const calls = serve(
      on('/branches', [branch]),
      on('/payment-methods', methods),
      on(`/sales/${sale.id}`, detail),
      on('cursor=next', { items: [second], next_cursor: null }),
      on('/sales?', { items: [sale], next_cursor: 'next' }),
    );
    startAsManager('/app/sales');

    expect(await screen.findByText('T1-000010')).toBeInTheDocument();
    await userEvent.click(await screen.findByRole('button', { name: 'Load more' }));
    expect(await screen.findByText('T1-000009')).toBeInTheDocument();

    await userEvent.type(screen.getByLabelText('Receipt number'), 't1-000010');
    await userEvent.click(screen.getByRole('button', { name: 'Find receipt' }));
    await waitFor(() => expect(calls.some((c) => c.url.includes('q=t1-000010') && !c.url.includes('from='))).toBe(true));

    await userEvent.click((await screen.findAllByRole('button', { name: 'T1-000010' }))[0]!);
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('White bread')).toBeInTheDocument();
    expect(within(dialog).getByText('Not confirmed')).toBeInTheDocument();
  });
});

describe('payment confirmations', () => {
  it('confirms the chosen payments with a statement reference', async () => {
    const pending = {
      id: id(71), sale_id: sale.id, receipt_number: 'T1-000010', completed_at: sale.completed_at, method_code: 'ecocash', method: 'EcoCash', currency: 'USD',
      amount_minor: 260, reference: 'MP1', register: 'Till 1', cashier: 'Rudo', status: 'pending_confirmation', decision: null,
    };
    const calls = serve(
      on('/payment-methods', methods),
      on('/payments/decisions', { updated: 1, outcome: 'confirmed' }, 'POST'),
      on('/payments?', { items: [pending], next_cursor: null, totals: [{ currency: 'USD', count: 1, amount_minor: 260 }] }),
    );
    startAsManager('/app/payments');

    await userEvent.click(await screen.findByLabelText('Choose T1-000010 EcoCash'));
    await userEvent.click(screen.getByRole('button', { name: /Confirm$/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText(/Statement reference/), 'STMT-88');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Confirm' }));

    expect(await screen.findByText('1 payment marked confirmed.')).toBeInTheDocument();
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ payment_ids: [pending.id], outcome: 'confirmed', reference: 'STMT-88' });
  });
});

describe('product import and bulk changes', () => {
  const bread = {
    product_id: id(20), sku: 'BREAD', name: 'White bread', unit: 'each', unit_price_minor: 120, tax_code: 'VAT15', tax_rate_bp: 1500,
    tax_inclusive: true, active: true, barcodes: [], version: 1, category_id: null, cost_minor: 95, reorder_level_milli: 10000, track_stock: true,
  };

  it('checks a CSV file first, then imports it', async () => {
    const report = (applied: boolean) => ({
      applied, summary: { create: 1, update: 1, unchanged: 0, errors: 0, new_categories: ['Bakery'] },
      rows: [
        { row: 1, action: 'update', sku: 'BREAD', name: 'White bread', errors: [], changes: ['price'] },
        { row: 2, action: 'create', sku: 'MILK-1L', name: 'Milk 1L', errors: [], changes: [] },
      ],
    });
    const calls = serve(
      on('/categories', []),
      on('/products/import', report(false), 'POST'),
      on('/products', [bread]),
    );
    startAsManager('/app/products');

    await userEvent.click(await screen.findByRole('button', { name: /Import/ }));
    const dialog = await screen.findByRole('dialog');
    const file = new File(['Name,SKU,Price,Category\nWhite bread,BREAD,1.30,\nMilk 1L,,0.95,Bakery\n'], 'products.csv', { type: 'text/csv' });
    await userEvent.upload(within(dialog).getByLabelText('Spreadsheet file'), file);

    expect(await within(dialog).findByText('1 new')).toBeInTheDocument();
    expect(within(dialog).getByText('New categories: Bakery')).toBeInTheDocument();
    const check = calls.find((c) => c.url.includes('/products/import'))!;
    expect(check.body).toEqual({ rows: [{ name: 'White bread', sku: 'BREAD', price_minor: 130 }, { name: 'Milk 1L', price_minor: 95, category: 'Bakery' }], dry_run: true });

    await userEvent.click(within(dialog).getByRole('button', { name: 'Import 2 products' }));
    await waitFor(() => expect(calls.filter((c) => c.url.includes('/products/import')).map((c) => (c.body as { dry_run: boolean }).dry_run)).toEqual([true, false]));
  });

  it('refuses an Excel workbook with a hint to save as CSV', async () => {
    serve(on('/categories', []), on('/products', [bread]));
    startAsManager('/app/products');
    await userEvent.click(await screen.findByRole('button', { name: /Import/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.upload(within(dialog).getByLabelText('Spreadsheet file'), new File(['x'], 'stock.xlsx'));
    expect(await within(dialog).findByText(/Save As → "CSV UTF-8"/)).toBeInTheDocument();
  });

  it('raises the price of the chosen products by a percentage', async () => {
    const calls = serve(
      on('/categories', []),
      on('/products/bulk', { updated: 1, products: [{ ...bread, unit_price_minor: 135, version: 2 }] }, 'POST'),
      on('/products', [bread]),
    );
    startAsManager('/app/products');

    await userEvent.click(await screen.findByLabelText('Choose White bread'));
    await userEvent.click(screen.getByRole('button', { name: 'Change price by %' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText('Percentage'), '10');
    await userEvent.selectOptions(within(dialog).getByLabelText('Round new prices up to'), '5');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Change prices' }));

    expect(await screen.findByText(/1 product updated/)).toBeInTheDocument();
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ product_ids: [bread.product_id], action: 'price_percent', percent: 10, round_to_minor: 5 });
    expect(screen.getByText('USD 1.35')).toBeInTheDocument();
  });
});
