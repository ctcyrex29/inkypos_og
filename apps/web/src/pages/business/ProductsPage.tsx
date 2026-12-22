import { fromDrafts, toDrafts, type BackOfficeProduct, type CategoryInfo, type GroupDraft, type ProductInput, type RecipeItemInput } from '@inkypos/core';
import { ChefHat, Download, FileUp, Pencil, Plus, ScanBarcode, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useAuth, useBusinessSession } from '@/auth/session';
import { PageHeader } from '@/components/page-header';
import { DataTable } from '@/components/data-table';
import { EmptyTableState } from '@/components/empty-state';
import { ChoiceGroup, FormDialog } from '@/components/form-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { describeError, money, parseMoney, parseQty, qty } from '@/lib/api';
import { addBarcode, insideInkyPosApp, scanBarcode } from '@/lib/native-app';
import { productsToSheet, saveText } from '@/lib/product-sheet';
import { useLoad } from '@/lib/use-load';
import { BulkBar, ImportDialog } from './ProductTools';

const NO_CATEGORY = 'none';

/** A product being added; `barcode` comes from a scan, `n` starts a fresh form for each one. */
type NewProduct = { kind: 'new'; barcode?: string; n: number };

/** Products and prices; tills receive changes on their next sync. */
export function ProductsPage() {
  const { client } = useAuth();
  const session = useBusinessSession();
  const restaurant = session.businessType !== 'retail';
  const [category, setCategory] = useState('all');
  const [editing, setEditing] = useState<BackOfficeProduct | NewProduct | null>(null);
  const startNew = (barcode?: string) => setEditing((e) => ({ kind: 'new', barcode, n: (e && 'kind' in e ? e.n : 0) + 1 }));
  const inApp = insideInkyPosApp();
  // The till app opens /app/products?barcode=<code> for a barcode it does not know.
  const [params, setParams] = useSearchParams();
  const linkedBarcode = params.get('barcode');
  useEffect(() => {
    if (!linkedBarcode) return;
    startNew(linkedBarcode);
    setParams({}, { replace: true });
  }, [linkedBarcode, setParams]);
  const [recipeFor, setRecipeFor] = useState<BackOfficeProduct | null>(null);
  const [importing, setImporting] = useState(false);
  const [selected, setSelected] = useState<Set<string>>(new Set());

  const products = useLoad(useCallback(() => client.listProducts('', category === 'all' ? undefined : category), [client, category]));
  const categories = useLoad(useCallback(() => client.listCategories(), [client]));
  const withBarcode = (code: string) => (products.data ?? []).find((p) => p.barcodes.includes(code));
  /** Scan an item: open it if it is already a product, otherwise start a new product with its barcode. */
  const scanProduct = async () => {
    const code = await scanBarcode();
    if (!code) return;
    const known = withBarcode(code);
    if (known) setEditing(known);
    else startNew(code);
  };
  const categoryName = (id: string | null | undefined) => (id ? (categories.data?.find((c) => c.id === id)?.name ?? '—') : '—');

  return (
    <>
      <PageHeader
        title="Products"
        description="Prices are in your business currency, tax included unless you say otherwise."
        action={{
          label: 'New product',
          onClick: () => startNew(),
          variant: 'default',
        }}
        secondary={
          <div className="flex flex-wrap gap-2">
            {inApp ? (
              <Button variant="outline" onClick={() => void scanProduct()}>
                <ScanBarcode /> Scan a product
              </Button>
            ) : null}
            <Button variant="outline" onClick={() => setImporting(true)}>
              <FileUp /> Import
            </Button>
            <Button
              variant="outline"
              disabled={!products.data?.length}
              onClick={() => void saveText(productsToSheet(products.data ?? [], categories.data ?? []), 'inkypos-products.csv')}
            >
              <Download /> Export
            </Button>
          </div>
        }
      />
      <div className="flex flex-wrap gap-2">
        <div className="flex-1 min-w-56">
          <Select value={category} onValueChange={setCategory}>
            <SelectTrigger aria-label="Category">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All categories</SelectItem>
              {(categories.data ?? []).map((c) => (
                <SelectItem key={c.id} value={c.id}>
                  {c.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
      </div>
      {products.error ? (
        <Alert variant="destructive">
          <AlertDescription>{products.error}</AlertDescription>
        </Alert>
      ) : null}
      <BulkBar
        chosen={(products.data ?? []).filter((p) => selected.has(p.product_id))}
        categories={categories.data ?? []}
        onClear={() => setSelected(new Set())}
        apply={async (change) => {
          const result = await client.bulkUpdateProducts([...selected], change);
          const changed = new Map(result.products.map((p) => [p.product_id, p]));
          products.setData((products.data ?? []).map((p) => changed.get(p.product_id) ?? p));
          setSelected(new Set());
          return result.updated;
        }}
      />
      <DataTable<BackOfficeProduct>
        selected={selected}
        onSelectedChange={setSelected}
        data={products.data ?? []}
        loading={products.loading}
        columns={[
          {
            key: 'name',
            label: 'Product',
            searchable: true,
            sortable: true,
            render: (_, p) => (
              <div>
                <div className="font-medium">{p.name}</div>
                <div className="text-xs text-muted-foreground">
                  {p.sku}
                  {p.barcodes.length ? ` · ${p.barcodes.join(', ')}` : ''}
                  {p.option_groups?.length ? ` · ${p.option_groups.length} option${p.option_groups.length === 1 ? '' : 's'}` : ''}
                </div>
              </div>
            ),
          },
          {
            key: 'category_id',
            label: 'Category',
            sortable: true,
            render: (id) => categoryName(id),
          },
          {
            key: 'unit_price_minor',
            label: 'Price',
            sortable: true,
            className: 'text-right',
            render: (price, p) => (
              <div>
                {money(price)}
                {p.unit !== 'each' ? <span className="text-muted-foreground"> / {p.unit}</span> : null}
              </div>
            ),
          },
          {
            key: 'cost_minor',
            label: 'Cost',
            sortable: true,
            className: 'text-right',
            render: (cost) => <span className="text-muted-foreground">{cost == null ? '—' : money(cost)}</span>,
          },
          {
            key: 'tax_rate_bp',
            label: 'Tax',
            sortable: true,
            render: (rate, p) => `${p.tax_code} ${(rate / 100).toFixed(1)}%`,
          },
          {
            key: 'active',
            label: 'Status',
            sortable: true,
            render: (active) => active ? <Badge variant="success">For sale</Badge> : <Badge variant="secondary">Off</Badge>,
          },
          {
            key: 'product_id',
            label: 'Actions',
            render: (_, p) => (
              <div className="flex gap-1 justify-end">
                {restaurant ? (
                  <Button variant="ghost" size="sm" onClick={() => setRecipeFor(p)} aria-label={`Recipe for ${p.name}`}>
                    <ChefHat />
                  </Button>
                ) : null}
                <Button variant="ghost" size="sm" onClick={() => setEditing(p)} aria-label={`Edit ${p.name}`}>
                  <Pencil />
                </Button>
              </div>
            ),
          },
        ]}
        searchableColumns={['name', 'sku']}
        rowKey="product_id"
        pageSize={15}
        emptyState={<EmptyTableState onAdd={() => startNew()} />}
      />
      {editing ? (
        <ProductDialog
          key={'kind' in editing ? `new-${editing.n}` : editing.product_id}
          product={'kind' in editing ? null : editing}
          initialBarcode={'kind' in editing ? editing.barcode : undefined}
          barcodeOwner={(code) => {
            const owner = withBarcode(code);
            return owner && ('kind' in editing || owner.product_id !== editing.product_id) ? owner.name : null;
          }}
          categories={categories.data ?? []}
          showOptions={restaurant}
          onClose={() => setEditing(null)}
          onSave={async (input, again) => {
            const isNew = 'kind' in editing;
            const saved = isNew ? await client.createProduct(input) : await client.updateProduct(editing.product_id, input);
            const list = products.data ?? [];
            products.setData(isNew ? [saved, ...list] : list.map((x) => (x.product_id === saved.product_id ? saved : x)));
            if (again) startNew();
            else setEditing(null);
          }}
        />
      ) : null}
      {recipeFor ? <RecipeDialog product={recipeFor} onClose={() => setRecipeFor(null)} /> : null}
      {importing ? (
        <ImportDialog
          onClose={() => setImporting(false)}
          importRows={(rows, dryRun) => client.importProducts(rows, dryRun)}
          onImported={() => {
            void products.reload();
            void categories.reload();
          }}
        />
      ) : null}
    </>
  );
}

function ProductDialog({
  product,
  initialBarcode,
  barcodeOwner,
  categories,
  showOptions,
  onClose,
  onSave,
}: {
  product: BackOfficeProduct | null;
  initialBarcode?: string;
  /** The name of another product that already has this barcode, or null. */
  barcodeOwner: (code: string) => string | null;
  categories: CategoryInfo[];
  showOptions: boolean;
  onClose: () => void;
  onSave: (input: ProductInput, again: boolean) => Promise<void>;
}) {
  const [barcodes, setBarcodes] = useState(() => product?.barcodes.join(', ') ?? initialBarcode ?? '');
  const taken = barcodes.split(/[\s,]+/).filter(Boolean).map((c) => ({ code: c, owner: barcodeOwner(c) })).filter((x) => x.owner);
  const inApp = insideInkyPosApp();
  const [unit, setUnit] = useState(product?.unit ?? 'each');
  const [active, setActive] = useState(product?.active ?? true);
  const [taxInclusive, setTaxInclusive] = useState(product?.tax_inclusive ?? true);
  const [trackStock, setTrackStock] = useState(product?.track_stock ?? true);
  const [categoryId, setCategoryId] = useState(product?.category_id ?? NO_CATEGORY);
  const [groups, setGroups] = useState<GroupDraft[]>(() => toDrafts(product?.option_groups));
  const setGroup = (i: number, patch: Partial<GroupDraft>) => setGroups(groups.map((g, j) => (j === i ? { ...g, ...patch } : g)));

  return (
    <FormDialog
      title={product ? `Edit ${product.name}` : 'New product'}
      description="Tills receive changes on their next sync. Cost and low-stock level stay in the back office."
      submitLabel="Save product"
      submitAgainLabel={product ? undefined : 'Save and add another'}
      wide
      onClose={onClose}
      onSubmit={async (f, { again }) => {
        const text = (k: string) => String(f.get(k) ?? '').trim();
        const price = parseMoney(text('price'));
        const rate = Number(text('tax_rate'));
        if (!text('name') || !text('sku')) throw new Error('Give the product a name and a SKU (your own short code).');
        if (price === null) throw new Error('Enter the price like 1.20.');
        if (!Number.isFinite(rate) || rate < 0 || rate > 100) throw new Error('Enter the tax rate as a percentage, e.g. 15.');
        const cost = text('cost') === '' ? null : parseMoney(text('cost'));
        if (cost === null && text('cost') !== '') throw new Error('Enter the cost like 0.95, or leave it empty.');
        const reorder = text('reorder') === '' ? null : parseQty(text('reorder'));
        if (reorder === null && text('reorder') !== '') throw new Error('Enter the low-stock level as a quantity, e.g. 5 or 2.5.');
        const optionGroups = showOptions ? fromDrafts(groups, product?.option_groups) : undefined;
        if (typeof optionGroups === 'string') throw new Error(optionGroups);
        await onSave(
          {
          name: text('name'),
          sku: text('sku'),
          unit_price_minor: price,
          unit,
          tax_code: text('tax_code') || (rate > 0 ? 'VAT15' : 'ZERO'),
          tax_rate_bp: Math.round(rate * 100),
          tax_inclusive: taxInclusive,
          active,
          barcodes: text('barcodes').split(/[\s,]+/).filter(Boolean),
          category_id: categoryId === NO_CATEGORY ? null : categoryId,
          cost_minor: cost,
          reorder_level_milli: reorder,
          track_stock: trackStock,
          ...(optionGroups ? { option_groups: optionGroups } : {}),
          },
          again,
        );
      }}
    >
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-2 sm:col-span-2">
          <Label htmlFor="name">Name</Label>
          <Input id="name" name="name" defaultValue={product?.name} placeholder="e.g. White bread 700g" />
        </div>
        <div className="space-y-2">
          <Label htmlFor="sku">SKU</Label>
          <Input id="sku" name="sku" defaultValue={product?.sku} placeholder="BREAD-700" />
        </div>
        <div className="space-y-2">
          <Label>Category</Label>
          <Select value={categoryId} onValueChange={setCategoryId}>
            <SelectTrigger aria-label="Product category">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={NO_CATEGORY}>No category</SelectItem>
              {categories.map((c) => (
                <SelectItem key={c.id} value={c.id}>
                  {c.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div className="space-y-2">
          <Label htmlFor="price">Price</Label>
          <Input id="price" name="price" inputMode="decimal" defaultValue={product ? (product.unit_price_minor / 100).toFixed(2) : ''} placeholder="1.20" />
        </div>
        <div className="space-y-2">
          <Label>Sold by</Label>
          <Select value={unit} onValueChange={(v) => setUnit(v as typeof unit)}>
            <SelectTrigger aria-label="Sold by">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="each">Each</SelectItem>
              <SelectItem value="kg">Kilogram</SelectItem>
              <SelectItem value="l">Litre</SelectItem>
            </SelectContent>
          </Select>
        </div>
        <div className="space-y-2">
          <Label htmlFor="tax_code">Tax code</Label>
          <Input id="tax_code" name="tax_code" defaultValue={product?.tax_code ?? 'VAT15'} />
        </div>
        <div className="space-y-2">
          <Label htmlFor="tax_rate">Tax rate (%)</Label>
          <Input id="tax_rate" name="tax_rate" inputMode="decimal" defaultValue={product ? String(product.tax_rate_bp / 100) : '15'} />
        </div>
        <div className="space-y-2">
          <Label htmlFor="cost">Cost (optional)</Label>
          <Input id="cost" name="cost" inputMode="decimal" defaultValue={product?.cost_minor == null ? '' : (product.cost_minor / 100).toFixed(2)} placeholder="Set by deliveries too" />
        </div>
        <div className="space-y-2">
          <Label htmlFor="reorder">Low-stock level (optional)</Label>
          <Input id="reorder" name="reorder" inputMode="decimal" defaultValue={product?.reorder_level_milli == null ? '' : qty(product.reorder_level_milli)} placeholder="e.g. 10" />
        </div>
        <div className="space-y-2 sm:col-span-2">
          <Label htmlFor="barcodes">Barcodes</Label>
          <div className="flex gap-2">
            <Input
              id="barcodes"
              name="barcodes"
              value={barcodes}
              onChange={(e) => setBarcodes(e.target.value)}
              placeholder={inApp ? 'Tap Scan, or type them' : 'Scan or type; separate several with commas'}
              autoComplete="off"
            />
            {inApp ? (
              <Button type="button" variant="outline" onClick={() => void scanBarcode().then((code) => code && setBarcodes((b) => addBarcode(b, code)))}>
                <ScanBarcode /> Scan
              </Button>
            ) : null}
          </div>
          {taken.map((t) => (
            <p key={t.code} className="text-xs text-destructive">
              {t.code} is already on {t.owner}.
            </p>
          ))}
        </div>
      </div>
      <div className="grid gap-3 sm:grid-cols-3">
        <ChoiceGroup label="Status" value={active ? 'on' : 'off'} onChange={(v) => setActive(v === 'on')} options={[{ value: 'on', label: 'For sale' }, { value: 'off', label: 'Not for sale' }]} />
        <ChoiceGroup label="Tax" value={taxInclusive ? 'in' : 'ex'} onChange={(v) => setTaxInclusive(v === 'in')} options={[{ value: 'in', label: 'Tax included' }, { value: 'ex', label: 'Tax added' }]} />
        <ChoiceGroup label="Stock" value={trackStock ? 'yes' : 'no'} onChange={(v) => setTrackStock(v === 'yes')} options={[{ value: 'yes', label: 'Counted as stock' }, { value: 'no', label: 'Made to order' }]} />
      </div>
      {showOptions ? (
        <div className="space-y-3 rounded-lg border p-3">
          <div>
            <div className="text-sm font-medium">Options</div>
            <p className="text-xs text-muted-foreground">Choices made when ordering, such as the relish with sadza. One choice per line; add “+0.50” to a choice that costs more.</p>
          </div>
          {groups.map((g, i) => (
            <div key={g.id ?? `new-${i}`} className="space-y-2 rounded-md border p-3">
              <div className="flex flex-wrap items-end gap-2">
                <div className="min-w-40 flex-1 space-y-1">
                  <Label htmlFor={`group-${i}`}>Option group {i + 1}</Label>
                  <Input id={`group-${i}`} value={g.name} onChange={(e) => setGroup(i, { name: e.target.value })} placeholder="e.g. Relish" />
                </div>
                <Button type="button" variant={g.required ? 'default' : 'outline'} size="sm" onClick={() => setGroup(i, { required: !g.required })}>
                  {g.required ? 'Must choose' : 'Optional'}
                </Button>
                <Button type="button" variant={g.multiple ? 'default' : 'outline'} size="sm" onClick={() => setGroup(i, { multiple: !g.multiple })}>
                  {g.multiple ? 'Several allowed' : 'Only one'}
                </Button>
                <Button type="button" variant="ghost" size="icon" onClick={() => setGroups(groups.filter((_, j) => j !== i))} aria-label={`Remove group ${i + 1}`}>
                  <Trash2 />
                </Button>
              </div>
              <Textarea value={g.text} onChange={(e) => setGroup(i, { text: e.target.value })} placeholder={'Beef stew +2.00\nRoad-runner chicken +2.50'} aria-label={`Choices for group ${i + 1}`} />
            </div>
          ))}
          <Button type="button" variant="outline" size="sm" onClick={() => setGroups([...groups, { name: '', required: true, multiple: false, text: '' }])}>
            <Plus /> Add option group
          </Button>
        </div>
      ) : null}
    </FormDialog>
  );
}

type RecipeLine = RecipeItemInput & { name: string; unit: string };

/**
 * What one portion uses. Lines for "every portion" always apply; lines tied to
 * an option apply only when it is chosen. Ingredients come off stock when the sale reaches the server.
 */
function RecipeDialog({ product, onClose }: { product: BackOfficeProduct; onClose: () => void }) {
  const { client } = useAuth();
  const recipe = useLoad(useCallback(() => client.getRecipe(product.product_id), [client, product.product_id]));
  const [lines, setLines] = useState<RecipeLine[] | null>(null);
  const [optionId, setOptionId] = useState('every');
  const [amount, setAmount] = useState('');
  const [search, setSearch] = useState('');
  const [found, setFound] = useState<BackOfficeProduct[]>([]);
  const [error, setError] = useState<string | null>(null);
  const options = (product.option_groups ?? []).flatMap((g) => g.options.map((o) => ({ id: o.id, label: `${g.name}: ${o.name}` })));
  const list: RecipeLine[] =
    lines ?? (recipe.data?.items ?? []).map((i) => ({ option_id: i.option_id, ingredient_id: i.ingredient_id, quantity_milli: i.quantity_milli, name: i.ingredient_name, unit: i.unit }));
  const appliesTo = (id: string | null) => (id ? (options.find((o) => o.id === id)?.label ?? 'a removed option') : 'Every portion');

  const find = async (text: string) => {
    setSearch(text);
    if (text.trim().length < 2) return setFound([]);
    try {
      setFound((await client.listProducts(text.trim())).filter((p) => p.product_id !== product.product_id).slice(0, 6));
    } catch (e) {
      setError(describeError(e));
    }
  };
  const add = (ingredient: BackOfficeProduct) => {
    const milli = parseQty(amount);
    if (!milli) return setError(`First enter how much one portion uses, in ${ingredient.unit === 'each' ? 'items' : ingredient.unit}, e.g. 0.25.`);
    setLines([...list, { option_id: optionId === 'every' ? null : optionId, ingredient_id: ingredient.product_id, quantity_milli: milli, name: ingredient.name, unit: ingredient.unit }]);
    setSearch('');
    setFound([]);
    setAmount('');
    setError(null);
  };

  return (
    <FormDialog
      title={`Recipe for ${product.name}`}
      description="What one portion uses. Ingredients come off stock when the sale reaches the server."
      submitLabel="Save recipe"
      wide
      onClose={onClose}
      onSubmit={async () => {
        await client.setRecipe(product.product_id, list.map(({ option_id, ingredient_id, quantity_milli }) => ({ option_id, ingredient_id, quantity_milli })));
        onClose();
      }}
    >
      {recipe.error ? (
        <Alert variant="destructive">
          <AlertDescription>{recipe.error}</AlertDescription>
        </Alert>
      ) : null}
      <div className="space-y-2 rounded-lg border p-3">
        {list.length === 0 ? <p className="text-sm text-muted-foreground">No ingredients yet.</p> : null}
        {list.map((item, i) => (
          <div key={`${item.ingredient_id}${item.option_id ?? ''}${i}`} className="flex items-center justify-between gap-3 text-sm">
            <span>
              <span className="font-medium">
                {qty(item.quantity_milli, item.unit)} {item.name}
              </span>
              <span className="text-muted-foreground"> · {appliesTo(item.option_id)}</span>
            </span>
            <Button type="button" variant="ghost" size="icon" onClick={() => setLines(list.filter((_, j) => j !== i))} aria-label={`Remove ${item.name}`}>
              <Trash2 />
            </Button>
          </div>
        ))}
      </div>
      <div className="space-y-3">
        <div className="text-sm font-medium">Add an ingredient</div>
        {options.length > 0 ? (
          <Select value={optionId} onValueChange={setOptionId}>
            <SelectTrigger aria-label="Applies to">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="every">Every portion</SelectItem>
              {options.map((o) => (
                <SelectItem key={o.id} value={o.id}>
                  Only with {o.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        ) : null}
        <div className="grid gap-3 sm:grid-cols-[8rem_1fr]">
          <Input value={amount} onChange={(e) => setAmount(e.target.value)} inputMode="decimal" placeholder="e.g. 0.25" aria-label="Amount per portion" />
          <div className="relative">
            <Input value={search} onChange={(e) => void find(e.target.value)} placeholder="Search products, e.g. Beef" aria-label="Ingredient" autoComplete="off" />
            {found.length ? (
              <div className="absolute z-10 mt-1 w-full rounded-md border bg-popover p-1 shadow-md">
                {found.map((p) => (
                  <button key={p.product_id} type="button" onClick={() => add(p)} className="block w-full rounded-sm px-2 py-1.5 text-left text-sm hover:bg-accent">
                    {p.name} <span className="text-muted-foreground">({p.unit === 'each' ? 'items' : p.unit})</span>
                  </button>
                ))}
              </div>
            ) : null}
          </div>
        </div>
        {error ? (
          <Alert variant="destructive">
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        ) : null}
      </div>
    </FormDialog>
  );
}
