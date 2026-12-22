import { presetPeriod, type SaleFilters, type SaleListItem } from '@inkypos/core';
import { Loader2, Printer, Search } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useAuth } from '@/auth/session';
import { PageHeader } from '@/components/app-shell';
import { BranchPicker, useBranch } from '@/components/branch-picker';
import { ExportMenu } from '@/components/export-menu';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { describeError, formatDate, money, qty } from '@/lib/api';
import { amount } from '@/lib/export';
import { useLoad } from '@/lib/use-load';

type Preset = 'today' | 'yesterday' | 'last7' | 'month' | 'lastMonth';
const PRESETS: { value: Preset; label: string }[] = [
  { value: 'today', label: 'Today' },
  { value: 'yesterday', label: 'Yesterday' },
  { value: 'last7', label: 'Last 7 days' },
  { value: 'month', label: 'This month' },
  { value: 'lastMonth', label: 'Last month' },
];

export const PAYMENT_STATE: Record<string, { label: string; variant: 'success' | 'warning' | 'destructive' | 'secondary' }> = {
  recorded: { label: 'Paid', variant: 'secondary' },
  pending_confirmation: { label: 'Not confirmed', variant: 'warning' },
  confirmed: { label: 'Confirmed', variant: 'success' },
  failed: { label: 'Failed', variant: 'destructive' },
};

/**
 * Every receipt: find one by number (a customer at the counter with a slip),
 * or look through a period by till, cashier or how it was paid.
 */
export function SalesPage() {
  const { client } = useAuth();
  const branch = useBranch();
  const [preset, setPreset] = useState<Preset>('today');
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [method, setMethod] = useState('all');
  const methods = useLoad(useCallback(() => client.listPaymentMethods(), [client]));
  const [items, setItems] = useState<SaleListItem[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<string | null>(null);

  const filters = useMemo((): SaleFilters => {
    const period = presetPeriod(preset);
    // A receipt number is looked up across all dates.
    return query
      ? { q: query }
      : { from: period.from, to: period.to, branch_id: branch.branches.length > 1 ? (branch.branchId ?? undefined) : undefined, method_code: method === 'all' ? undefined : method };
  }, [preset, query, method, branch.branchId, branch.branches.length]);

  const load = useCallback(
    async (after: string | null) => {
      setLoading(true);
      setError(null);
      try {
        const page = await client.listSales({ ...filters, cursor: after });
        setItems((old) => (after ? [...old, ...page.items] : page.items));
        setCursor(page.next_cursor);
      } catch (e) {
        setError(describeError(e));
      } finally {
        setLoading(false);
      }
    },
    [client, filters],
  );
  useEffect(() => {
    void load(null);
  }, [load]);

  const totals = useMemo(() => {
    const by = new Map<string, number>();
    for (const s of items) by.set(s.currency, (by.get(s.currency) ?? 0) + s.total_minor);
    return [...by].map(([c, t]) => money(t, c)).join(' · ');
  }, [items]);

  return (
    <>
      <PageHeader
        title="Sales"
        description="Every receipt from your tills. Type a receipt number to find it on any date."
        actions={
          <>
            <BranchPicker branch={branch} />
            <ExportMenu
              name="sales"
              build={() =>
                loading && items.length === 0
                  ? null
                  : {
                      title: 'Sales',
                      period: filters.from ? `${filters.from} to ${filters.to}` : undefined,
                      tables: [
                        {
                          title: 'Receipts',
                          columns: ['Receipt', 'Date', 'Till', 'Cashier', 'Customer', 'Paid by', 'Currency', 'Total', 'Tax', 'Refunded'],
                          rows: items.map((s) => [
                            s.receipt_number, formatDate(s.completed_at), s.register ?? '', s.cashier ?? '', s.customer ?? '',
                            s.payments.map((p) => p.method).join(' + '), s.currency, amount(s.total_minor), amount(s.tax_minor), amount(s.refunded_minor),
                          ]),
                          note: cursor ? 'Only the receipts loaded on screen. Press "Load more" for the rest before exporting.' : undefined,
                        },
                      ],
                    }
              }
            />
          </>
        }
      />
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <form
          className="flex gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            setQuery(search.trim());
          }}
        >
          <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Receipt number, e.g. T1-000123" aria-label="Receipt number" className="w-64" />
          <Button type="submit" variant="outline" aria-label="Find receipt">
            <Search />
          </Button>
          {query ? (
            <Button
              type="button"
              variant="ghost"
              onClick={() => {
                setSearch('');
                setQuery('');
              }}
            >
              Clear
            </Button>
          ) : null}
        </form>
        {!query ? (
          <>
            <Select value={preset} onValueChange={(v) => setPreset(v as Preset)}>
              <SelectTrigger className="w-40" aria-label="Period">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {PRESETS.map((p) => (
                  <SelectItem key={p.value} value={p.value}>
                    {p.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Select value={method} onValueChange={setMethod}>
              <SelectTrigger className="w-48" aria-label="Paid by">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">Any payment type</SelectItem>
                {(methods.data ?? []).map((m) => (
                  <SelectItem key={m.code} value={m.code}>
                    {m.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </>
        ) : null}
        {items.length ? <span className="ml-auto text-sm text-muted-foreground">{items.length}{cursor ? '+' : ''} receipts · {totals}</span> : null}
      </div>
      {error ? (
        <Alert variant="destructive" className="mb-4">
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}
      <Card className="py-0">
        <CardContent className="px-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="pl-4">Receipt</TableHead>
                <TableHead>When</TableHead>
                <TableHead>Till · cashier</TableHead>
                <TableHead>Paid by</TableHead>
                <TableHead className="pr-4 text-right">Total</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {!loading && items.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={5} className="py-8 text-center text-muted-foreground">
                    {query ? `No receipt matches ${query}.` : 'No sales in this period.'}
                  </TableCell>
                </TableRow>
              ) : null}
              {items.map((s) => (
                <TableRow key={s.id} className="cursor-pointer" onClick={() => setOpen(s.id)}>
                  <TableCell className="pl-4 font-medium">
                    <button type="button" className="hover:underline" onClick={() => setOpen(s.id)}>
                      {s.receipt_number}
                    </button>
                    {s.refund_state !== 'none' ? (
                      <Badge variant="destructive" className="ml-2">
                        {s.refund_state === 'full' ? 'Refunded' : 'Part refunded'}
                      </Badge>
                    ) : null}
                    {s.customer ? <div className="text-xs text-muted-foreground">{s.customer}</div> : null}
                  </TableCell>
                  <TableCell>{formatDate(s.completed_at)}</TableCell>
                  <TableCell className="text-muted-foreground">
                    {s.register ?? '—'} · {s.cashier ?? '—'}
                  </TableCell>
                  <TableCell>
                    <div className="flex flex-wrap gap-1">
                      {s.payments.map((p) => (
                        <Badge key={p.id} variant={PAYMENT_STATE[p.status]?.variant ?? 'secondary'} title={PAYMENT_STATE[p.status]?.label}>
                          {p.method}
                        </Badge>
                      ))}
                    </div>
                  </TableCell>
                  <TableCell className="pr-4 text-right">{money(s.total_minor, s.currency)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </CardContent>
      </Card>
      <div className="mt-4 flex justify-center">
        {loading ? (
          <Loader2 className="animate-spin text-muted-foreground" aria-label="Loading" />
        ) : cursor ? (
          <Button variant="outline" onClick={() => void load(cursor)}>
            Load more
          </Button>
        ) : null}
      </div>
      {open ? <ReceiptDialog saleId={open} onClose={() => setOpen(null)} /> : null}
    </>
  );
}

function ReceiptDialog({ saleId, onClose }: { saleId: string; onClose: () => void }) {
  const { client } = useAuth();
  const sale = useLoad(useCallback(() => client.getSale(saleId), [client, saleId]));
  const s = sale.data;

  return (
    <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Receipt {s?.receipt_number ?? ''}</DialogTitle>
          <DialogDescription>
            {s ? `${formatDate(s.completed_at)} · ${s.register ?? 'Till'} · ${s.cashier ?? ''}` : 'Loading…'}
          </DialogDescription>
        </DialogHeader>
        {sale.error ? (
          <Alert variant="destructive">
            <AlertDescription>{sale.error}</AlertDescription>
          </Alert>
        ) : null}
        {s ? (
          <div className="space-y-4 text-sm" id="receipt-print">
            {s.customer || s.table_label ? (
              <div className="text-muted-foreground">
                {s.customer ? `Customer: ${s.customer}` : ''}
                {s.table_label ? ` Table ${s.table_label}` : ''}
              </div>
            ) : null}
            <table className="w-full">
              <tbody>
                {s.lines.map((l) => (
                  <tr key={l.id} className="align-top">
                    <td className="py-1">
                      {l.name}
                      <div className="text-xs text-muted-foreground">
                        {qty(l.quantity_milli)} × {money(l.unit_price_minor, s.currency)}
                        {l.discount_minor ? ` · less ${money(l.discount_minor, s.currency)}` : ''}
                        {l.options.length ? ` · ${l.options.join(', ')}` : ''}
                        {l.refunded_quantity_milli ? ` · ${qty(l.refunded_quantity_milli)} refunded` : ''}
                      </div>
                    </td>
                    <td className="py-1 text-right">{money(l.line_total_minor, s.currency)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <div className="space-y-1 border-t pt-2">
              {s.discount_minor ? <Row label="Discount" value={`-${money(s.discount_minor, s.currency)}`} /> : null}
              <Row label="Tax included" value={money(s.tax_minor, s.currency)} />
              <Row label="Total" value={money(s.total_minor, s.currency)} strong />
            </div>
            <div className="space-y-1 border-t pt-2">
              {s.payments.map((p) => (
                <div key={p.id} className="flex items-center justify-between gap-2">
                  <span>
                    {p.method}
                    {p.reference ? <span className="text-muted-foreground"> · {p.reference}</span> : null}
                  </span>
                  <span className="flex items-center gap-2">
                    {p.status !== 'recorded' ? <Badge variant={PAYMENT_STATE[p.status]?.variant ?? 'secondary'}>{PAYMENT_STATE[p.status]?.label ?? p.status}</Badge> : null}
                    {money(p.amount_minor, p.currency)}
                  </span>
                </div>
              ))}
              {s.change_minor ? <Row label="Change" value={money(s.change_minor, s.currency)} /> : null}
            </div>
            {s.refunds.length ? (
              <div className="space-y-1 border-t pt-2">
                <div className="font-medium">Refunds</div>
                {s.refunds.map((r) => (
                  <div key={r.id} className="flex justify-between gap-2 text-destructive">
                    <span>
                      {r.receipt_number} · {formatDate(r.refunded_at)} · {r.reason}
                      {r.by ? ` · ${r.by}` : ''}
                    </span>
                    <span>-{money(r.total_minor, s.currency)}</span>
                  </div>
                ))}
              </div>
            ) : null}
          </div>
        ) : null}
        {s ? (
          <div className="flex justify-end print:hidden">
            <Button variant="outline" onClick={() => window.print()}>
              <Printer /> Print
            </Button>
          </div>
        ) : null}
      </DialogContent>
    </Dialog>
  );
}

function Row({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div className={strong ? 'flex justify-between font-semibold' : 'flex justify-between text-muted-foreground'}>
      <span>{label}</span>
      <span>{value}</span>
    </div>
  );
}
