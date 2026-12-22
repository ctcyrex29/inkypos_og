import type { BackOfficeProduct, CategoryInfo, ProductBulkAction, ProductImportReport, ProductImportRow } from '@inkypos/core';
import { Download, FileUp, Loader2, X } from 'lucide-react';
import { useState } from 'react';
import { FormDialog } from '@/components/form-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { describeError, parseMoney } from '@/lib/api';
import { readProductSheet, saveText, sheetTemplate, type SheetRow } from '@/lib/product-sheet';

const MAX_ROWS = 2000;

const ACTION_LABEL: Record<ProductImportReport['rows'][number]['action'], { label: string; variant: 'success' | 'secondary' | 'destructive' | 'outline' }> = {
  create: { label: 'New', variant: 'success' },
  update: { label: 'Change', variant: 'outline' },
  unchanged: { label: 'Same', variant: 'secondary' },
  error: { label: 'Problem', variant: 'destructive' },
};

/**
 * Import products from a spreadsheet saved as CSV: read it here, have the
 * server check every row (nothing is saved), then import all of it at once.
 * Rows are matched to products by SKU, then by barcode; blank cells keep what is there.
 */
export function ImportDialog({ onClose, onImported, importRows }: { onClose: () => void; onImported: () => void; importRows: (rows: ProductImportRow[], dryRun: boolean) => Promise<ProductImportReport> }) {
  const [fileName, setFileName] = useState<string | null>(null);
  const [sheet, setSheet] = useState<SheetRow[] | null>(null);
  const [ignored, setIgnored] = useState<string[]>([]);
  const [report, setReport] = useState<ProductImportReport | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<ProductImportReport | null>(null);

  const readFile = async (file: File) => {
    setError(null);
    setReport(null);
    setSheet(null);
    setFileName(file.name);
    if (/\.xlsx?$/i.test(file.name)) {
      setError('That is an Excel workbook. In Excel choose File → Save As → "CSV UTF-8", then choose the .csv file here.');
      return;
    }
    try {
      const read = readProductSheet(await file.text());
      if (read.rows.length === 0) throw new Error('The file has column names but no products under them.');
      if (read.rows.length > MAX_ROWS) throw new Error(`The file has ${read.rows.length} products; import at most ${MAX_ROWS} at a time.`);
      setSheet(read.rows);
      setIgnored(read.ignored);
      if (read.rows.some((r) => r.problems.length)) return;
      setBusy(true);
      setReport(await importRows(read.rows.map((r) => r.row), true));
    } catch (e) {
      setError(e instanceof Error && !('status' in e) ? e.message : describeError(e));
    } finally {
      setBusy(false);
    }
  };

  const runImport = async () => {
    if (!sheet) return;
    setBusy(true);
    setError(null);
    try {
      setDone(await importRows(sheet.map((r) => r.row), false));
      onImported();
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  };

  const fileProblems = (sheet ?? []).filter((r) => r.problems.length);
  // Server rows are numbered from 1; spreadsheet lines start at 2 (after the header).
  const shown = report ? report.rows.filter((r) => r.action !== 'unchanged') : [];
  const s = (done ?? report)?.summary;

  return (
    <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>Import products</DialogTitle>
          <DialogDescription>
            Fill in the template in Excel or Google Sheets and save it as CSV. Products are matched by SKU or barcode; blank cells leave things as they are. Nothing is saved until you press Import.
          </DialogDescription>
        </DialogHeader>
        {done ? (
          <Alert>
            <AlertDescription>
              Imported: {done.summary.create} new, {done.summary.update} changed. Tills receive the changes on their next sync.
            </AlertDescription>
          </Alert>
        ) : (
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" onClick={() => void saveText(sheetTemplate(), 'inkypos-products-template.csv')}>
              <Download /> Template
            </Button>
            <Label className="inline-flex cursor-pointer items-center gap-2 rounded-md border bg-primary px-3 py-2 text-sm font-medium text-primary-foreground">
              <FileUp className="size-4" /> {fileName ? 'Choose another file' : 'Choose CSV file'}
              <input
                type="file"
                accept=".csv,text/csv,.xlsx,.xls"
                className="sr-only"
                aria-label="Spreadsheet file"
                onChange={(e) => {
                  const f = e.target.files?.[0];
                  if (f) void readFile(f);
                  e.target.value = '';
                }}
              />
            </Label>
            {fileName ? <span className="text-sm text-muted-foreground">{fileName}</span> : null}
            {busy ? <Loader2 className="animate-spin text-muted-foreground" aria-label="Checking" /> : null}
          </div>
        )}
        {error ? (
          <Alert variant="destructive">
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        ) : null}
        {ignored.length && !done ? <p className="text-xs text-muted-foreground">Columns not used: {ignored.join(', ')}.</p> : null}
        {fileProblems.length ? (
          <div className="space-y-1 text-sm">
            <p className="font-medium text-destructive">Fix these in the file, save, and choose it again:</p>
            {fileProblems.slice(0, 50).map((r) => (
              <p key={r.line}>
                Line {r.line}: {r.problems.join(' ')}
              </p>
            ))}
          </div>
        ) : null}
        {s && !done ? (
          <div className="flex flex-wrap gap-2 text-sm">
            <Badge variant="success">{s.create} new</Badge>
            <Badge variant="outline">{s.update} changed</Badge>
            <Badge variant="secondary">{s.unchanged} the same</Badge>
            {s.errors ? <Badge variant="destructive">{s.errors} with problems</Badge> : null}
            {s.new_categories.length ? <span className="text-muted-foreground">New categories: {s.new_categories.join(', ')}</span> : null}
          </div>
        ) : null}
        {shown.length && !done ? (
          <div className="max-h-80 overflow-y-auto rounded-md border">
            <table className="w-full text-sm">
              <thead className="sticky top-0 bg-muted text-left">
                <tr>
                  <th className="px-2 py-1">Line</th>
                  <th className="px-2 py-1">Product</th>
                  <th className="px-2 py-1">What happens</th>
                </tr>
              </thead>
              <tbody>
                {shown.map((r) => (
                  <tr key={r.row} className="border-t align-top">
                    <td className="px-2 py-1">{r.row + 1}</td>
                    <td className="px-2 py-1">
                      {r.name ?? '—'}
                      {r.sku ? <div className="text-xs text-muted-foreground">{r.sku}</div> : null}
                    </td>
                    <td className="px-2 py-1">
                      <Badge variant={ACTION_LABEL[r.action].variant}>{ACTION_LABEL[r.action].label}</Badge>
                      {r.changes.length ? <span className="ml-2 text-muted-foreground">{r.changes.join(', ')}</span> : null}
                      {r.errors.map((m) => (
                        <div key={m} className="text-destructive">
                          {m}
                        </div>
                      ))}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : null}
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {done ? 'Close' : 'Cancel'}
          </Button>
          {!done ? (
            <Button disabled={!report || report.summary.errors > 0 || busy || report.summary.create + report.summary.update === 0} onClick={() => void runImport()}>
              {busy ? <Loader2 className="animate-spin" /> : null} Import {report ? report.summary.create + report.summary.update : ''} products
            </Button>
          ) : null}
        </div>
      </DialogContent>
    </Dialog>
  );
}

type BulkKind = 'price_percent' | 'price_amount' | 'set_category' | 'set_active';

/** The bar shown while products are chosen: change prices, category or whether they are for sale, all at once. */
export function BulkBar({
  chosen,
  categories,
  onClear,
  apply,
}: {
  chosen: BackOfficeProduct[];
  categories: CategoryInfo[];
  onClear: () => void;
  apply: (change: ProductBulkAction) => Promise<number>;
}) {
  const [kind, setKind] = useState<BulkKind | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const run = async (change: ProductBulkAction) => {
    const n = await apply(change);
    setNotice(`${n} product${n === 1 ? '' : 's'} updated. Tills receive the change on their next sync.`);
    setKind(null);
  };

  return (
    <>
      {notice ? (
        <Alert>
          <AlertDescription>{notice}</AlertDescription>
        </Alert>
      ) : null}
      {chosen.length ? (
        <div className="sticky top-2 z-10 flex flex-wrap items-center gap-2 rounded-lg border bg-card p-3 shadow-sm">
          <span className="mr-auto text-sm">{chosen.length} chosen</span>
          <Button variant="outline" size="sm" onClick={() => setKind('price_percent')}>
            Change price by %
          </Button>
          <Button variant="outline" size="sm" onClick={() => setKind('price_amount')}>
            Change price by amount
          </Button>
          <Button variant="outline" size="sm" onClick={() => setKind('set_category')}>
            Move to category
          </Button>
          <Button variant="outline" size="sm" onClick={() => void run({ action: 'set_active', active: false })}>
            Take off sale
          </Button>
          <Button variant="outline" size="sm" onClick={() => void run({ action: 'set_active', active: true })}>
            Put on sale
          </Button>
          <Button variant="ghost" size="sm" onClick={onClear} aria-label="Clear choice">
            <X />
          </Button>
        </div>
      ) : null}
      {kind === 'price_percent' || kind === 'price_amount' ? (
        <FormDialog
          title={kind === 'price_percent' ? 'Change prices by a percentage' : 'Change prices by an amount'}
          description={`${chosen.length} products. Use a minus sign to lower prices.`}
          submitLabel="Change prices"
          onClose={() => setKind(null)}
          onSubmit={async (form) => {
            const text = String(form.get('by') ?? '').trim();
            const negative = text.startsWith('-');
            const round = Number(form.get('round') ?? 1) as 1 | 5 | 10 | 50 | 100;
            if (kind === 'price_percent') {
              const percent = Number(text.replace(',', '.').replace('%', ''));
              if (!Number.isFinite(percent) || percent === 0 || percent < -90 || percent > 1000) throw new Error('Type a percentage such as 10 or -5.');
              await run({ action: 'price_percent', percent, round_to_minor: round });
            } else {
              const minor = parseMoney(text.replace(/^[-+]/, ''));
              if (!minor) throw new Error('Type an amount such as 0.20 or -0.10.');
              await run({ action: 'price_amount', amount_minor: negative ? -minor : minor, round_to_minor: round });
            }
          }}
        >
          <div className="space-y-2">
            <Label htmlFor="by">{kind === 'price_percent' ? 'Percentage' : 'Amount'}</Label>
            <Input id="by" name="by" autoFocus inputMode="decimal" placeholder={kind === 'price_percent' ? 'e.g. 10' : 'e.g. 0.20'} />
          </div>
          <div className="space-y-2">
            <Label htmlFor="round">Round new prices up to</Label>
            <select id="round" name="round" defaultValue="1" className="h-9 w-full rounded-md border bg-transparent px-3 text-sm">
              <option value="1">The cent</option>
              <option value="5">5 cents</option>
              <option value="10">10 cents</option>
              <option value="50">50 cents</option>
              <option value="100">Whole units</option>
            </select>
          </div>
        </FormDialog>
      ) : null}
      {kind === 'set_category' ? <CategoryChoice count={chosen.length} categories={categories} onClose={() => setKind(null)} onChoose={(id) => run({ action: 'set_category', category_id: id })} /> : null}
    </>
  );
}

function CategoryChoice({ count, categories, onClose, onChoose }: { count: number; categories: CategoryInfo[]; onClose: () => void; onChoose: (id: string | null) => Promise<void> }) {
  const [value, setValue] = useState('none');
  return (
    <FormDialog title="Move to category" description={`${count} products`} submitLabel="Move" onClose={onClose} onSubmit={async () => onChoose(value === 'none' ? null : value)}>
      <Select value={value} onValueChange={setValue}>
        <SelectTrigger aria-label="Category">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="none">No category</SelectItem>
          {categories.map((c) => (
            <SelectItem key={c.id} value={c.id}>
              {c.name}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </FormDialog>
  );
}
