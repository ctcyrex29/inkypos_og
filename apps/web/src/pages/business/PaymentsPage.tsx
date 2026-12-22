import type { PaymentFilters, PaymentPage, PendingPayment } from '@inkypos/core';
import { Check, Loader2, RotateCcw, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useAuth } from '@/auth/session';
import { PageHeader, StatCard } from '@/components/app-shell';
import { FormDialog } from '@/components/form-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { describeError, formatDate, money } from '@/lib/api';
import { useLoad } from '@/lib/use-load';

type State = NonNullable<PaymentFilters['state']>;
type Outcome = 'confirmed' | 'failed' | 'pending';

/**
 * EcoCash, transfers and other payments the till could not check itself.
 * Tick them off against the statement: confirmed, or failed (the money never
 * came). The till's record is never changed; a decision can be undone.
 */
export function PaymentsPage() {
  const { client } = useAuth();
  const [state, setState] = useState<State>('pending');
  const [method, setMethod] = useState('all');
  const methods = useLoad(useCallback(() => client.listPaymentMethods(), [client]));
  const [page, setPage] = useState<PaymentPage | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [deciding, setDeciding] = useState<Outcome | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const filters = useMemo((): PaymentFilters => ({ state, method_code: method === 'all' ? undefined : method }), [state, method]);

  const load = useCallback(
    async (after: string | null) => {
      setLoading(true);
      setError(null);
      try {
        const next = await client.listPayments({ ...filters, cursor: after });
        setPage((old) => (after && old ? { ...next, items: [...old.items, ...next.items] } : next));
        if (!after) setSelected(new Set());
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

  const items = page?.items ?? [];
  const allChosen = items.length > 0 && items.every((p) => selected.has(p.id));
  const toggle = (id: string) =>
    setSelected((s) => {
      const n = new Set(s);
      if (n.has(id)) n.delete(id);
      else n.add(id);
      return n;
    });
  const chosen = items.filter((p) => selected.has(p.id));
  const chosenTotal = summarise(chosen);

  const decide = async (outcome: Outcome, reference?: string, note?: string) => {
    const ids = [...selected];
    await client.decidePayments({ payment_ids: ids, outcome, reference: reference || undefined, note: note || undefined });
    setNotice(`${ids.length} payment${ids.length === 1 ? '' : 's'} ${outcome === 'pending' ? 'put back to waiting' : `marked ${outcome}`}.`);
    setDeciding(null);
    await load(null);
  };

  return (
    <>
      <PageHeader
        title="Confirm payments"
        description="Check EcoCash, bank transfers and other payments against your statement. Failed payments are left out of takings."
        actions={
          <Select value={method} onValueChange={setMethod}>
            <SelectTrigger className="w-48" aria-label="Payment type">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All payment types</SelectItem>
              {(methods.data ?? [])
                .filter((m) => m.initial_status === 'pending_confirmation')
                .map((m) => (
                  <SelectItem key={m.code} value={m.code}>
                    {m.name}
                  </SelectItem>
                ))}
            </SelectContent>
          </Select>
        }
      />
      <Tabs value={state} onValueChange={(v) => setState(v as State)} className="mb-4">
        <TabsList>
          <TabsTrigger value="pending">Waiting</TabsTrigger>
          <TabsTrigger value="confirmed">Confirmed</TabsTrigger>
          <TabsTrigger value="failed">Failed</TabsTrigger>
        </TabsList>
      </Tabs>
      {page && page.totals.length ? (
        <div className="mb-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {page.totals.map((t) => (
            <StatCard key={t.currency} label={`${t.currency} ${state === 'pending' ? 'waiting' : state}`} value={money(t.amount_minor, t.currency)} hint={`${t.count} payment${t.count === 1 ? '' : 's'}`} />
          ))}
        </div>
      ) : null}
      {notice ? (
        <Alert className="mb-4">
          <AlertDescription>{notice}</AlertDescription>
        </Alert>
      ) : null}
      {error ? (
        <Alert variant="destructive" className="mb-4">
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}
      {selected.size ? (
        <div className="sticky top-2 z-10 mb-4 flex flex-wrap items-center gap-2 rounded-lg border bg-card p-3 shadow-sm">
          <span className="mr-auto text-sm">
            {selected.size} chosen · {chosenTotal}
          </span>
          {state === 'pending' ? (
            <>
              <Button onClick={() => setDeciding('confirmed')}>
                <Check /> Confirm
              </Button>
              <Button variant="outline" onClick={() => setDeciding('failed')}>
                <X /> Mark failed
              </Button>
            </>
          ) : (
            <Button variant="outline" onClick={() => setDeciding('pending')}>
              <RotateCcw /> Put back to waiting
            </Button>
          )}
        </div>
      ) : null}
      <Card className="py-0">
        <CardContent className="px-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="w-10 pl-4">
                  <input
                    type="checkbox"
                    aria-label="Choose all"
                    checked={allChosen}
                    onChange={() => setSelected(allChosen ? new Set() : new Set(items.map((p) => p.id)))}
                  />
                </TableHead>
                <TableHead>When</TableHead>
                <TableHead>Receipt</TableHead>
                <TableHead>Type · reference</TableHead>
                <TableHead>Till · cashier</TableHead>
                {state !== 'pending' ? <TableHead>Decided</TableHead> : null}
                <TableHead className="pr-4 text-right">Amount</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {!loading && items.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={7} className="py-8 text-center text-muted-foreground">
                    {state === 'pending' ? 'Nothing waiting. Every payment has been checked.' : `No ${state} payments.`}
                  </TableCell>
                </TableRow>
              ) : null}
              {items.map((p) => (
                <PaymentRow key={p.id} p={p} chosen={selected.has(p.id)} onToggle={() => toggle(p.id)} showDecision={state !== 'pending'} />
              ))}
            </TableBody>
          </Table>
        </CardContent>
      </Card>
      <div className="mt-4 flex justify-center">
        {loading ? (
          <Loader2 className="animate-spin text-muted-foreground" aria-label="Loading" />
        ) : page?.next_cursor ? (
          <Button variant="outline" onClick={() => void load(page.next_cursor)}>
            Load more
          </Button>
        ) : null}
      </div>
      {deciding ? (
        <FormDialog
          title={deciding === 'confirmed' ? 'Confirm payments' : deciding === 'failed' ? 'Mark payments failed' : 'Put back to waiting'}
          description={`${selected.size} payment${selected.size === 1 ? '' : 's'} · ${chosenTotal}${deciding === 'failed' ? '. They will be left out of takings.' : ''}`}
          submitLabel={deciding === 'confirmed' ? 'Confirm' : deciding === 'failed' ? 'Mark failed' : 'Put back'}
          onClose={() => setDeciding(null)}
          onSubmit={async (form) => decide(deciding, String(form.get('reference') ?? ''), String(form.get('note') ?? ''))}
        >
          {deciding !== 'pending' ? (
            <>
              {deciding === 'confirmed' ? (
                <div className="space-y-2">
                  <Label htmlFor="reference">Statement reference (optional)</Label>
                  <Input id="reference" name="reference" maxLength={120} />
                </div>
              ) : null}
              <div className="space-y-2">
                <Label htmlFor="note">Note (optional)</Label>
                <Input id="note" name="note" maxLength={500} placeholder={deciding === 'failed' ? 'e.g. Not on the EcoCash statement' : undefined} />
              </div>
            </>
          ) : null}
        </FormDialog>
      ) : null}
    </>
  );
}

function PaymentRow({ p, chosen, onToggle, showDecision }: { p: PendingPayment; chosen: boolean; onToggle: () => void; showDecision: boolean }) {
  return (
    <TableRow data-state={chosen ? 'selected' : undefined}>
      <TableCell className="pl-4">
        <input type="checkbox" aria-label={`Choose ${p.receipt_number} ${p.method}`} checked={chosen} onChange={onToggle} />
      </TableCell>
      <TableCell>{formatDate(p.completed_at)}</TableCell>
      <TableCell className="font-medium">{p.receipt_number}</TableCell>
      <TableCell>
        {p.method}
        {p.reference ? <div className="font-mono text-xs text-muted-foreground">{p.reference}</div> : <div className="text-xs text-warning">No reference</div>}
      </TableCell>
      <TableCell className="text-muted-foreground">
        {p.register ?? '—'} · {p.cashier ?? '—'}
      </TableCell>
      {showDecision ? (
        <TableCell className="text-sm text-muted-foreground">
          {p.decision ? (
            <>
              {formatDate(p.decision.decided_at)}
              {p.decision.decided_by ? ` · ${p.decision.decided_by}` : ''}
              {p.decision.reference ? <div className="font-mono text-xs">{p.decision.reference}</div> : null}
              {p.decision.note ? <div className="text-xs">{p.decision.note}</div> : null}
            </>
          ) : null}
        </TableCell>
      ) : null}
      <TableCell className="pr-4 text-right">{money(p.amount_minor, p.currency)}</TableCell>
    </TableRow>
  );
}

function summarise(payments: PendingPayment[]): string {
  const by = new Map<string, number>();
  for (const p of payments) by.set(p.currency, (by.get(p.currency) ?? 0) + p.amount_minor);
  return [...by].map(([c, t]) => money(t, c)).join(' · ');
}
