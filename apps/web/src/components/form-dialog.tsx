import { Loader2 } from 'lucide-react';
import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { describeError } from '@/lib/api';
import { cn } from '@/lib/utils';

/**
 * A dialog holding a form. Values are read from the submitted form (autofill-safe);
 * throw from onSubmit to show a message, return normally to finish.
 */
export function FormDialog({
  title,
  description,
  submitLabel,
  submitAgainLabel,
  destructive,
  wide,
  onClose,
  onSubmit,
  children,
}: {
  title: string;
  description?: string;
  submitLabel: string;
  /** A second save button for entering several in a row; onSubmit is told which was pressed. */
  submitAgainLabel?: string;
  destructive?: boolean;
  wide?: boolean;
  onClose: () => void;
  onSubmit: (form: FormData, options: { again: boolean }) => Promise<void>;
  children: ReactNode;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const again = useRef(false);
  const submit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const submitter = (e.nativeEvent as SubmitEvent).submitter;
    if (submitter) again.current = false;
    setBusy(true);
    setError(null);
    try {
      await onSubmit(new FormData(e.currentTarget), { again: again.current });
    } catch (err) {
      setError(describeError(err));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className={cn('max-h-[90svh] overflow-y-auto', wide && 'sm:max-w-2xl')}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description ? <DialogDescription>{description}</DialogDescription> : null}
        </DialogHeader>
        <form onSubmit={submit} className="space-y-4" noValidate>
          {children}
          {error ? (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          ) : null}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>
              Cancel
            </Button>
            {submitAgainLabel ? (
              // type=button, so Enter (and a scanner's Enter) still means the main save.
              <Button
                type="button"
                variant="secondary"
                disabled={busy}
                onClick={(e) => {
                  again.current = true;
                  e.currentTarget.form?.requestSubmit();
                }}
              >
                {submitAgainLabel}
              </Button>
            ) : null}
            <Button type="submit" variant={destructive ? 'destructive' : 'default'} disabled={busy}>
              {busy ? <Loader2 className="animate-spin" /> : null} {submitLabel}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

/** A row of choice buttons (one selected), styled like shadcn toggle cards. */
export function ChoiceGroup<T extends string>({
  label,
  value,
  options,
  onChange,
}: {
  label: string;
  value: T;
  options: { value: T; label: string; hint?: string }[];
  onChange: (value: T) => void;
}) {
  return (
    <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={label}>
      {options.map((o) => (
        <button
          key={o.value}
          type="button"
          role="radio"
          aria-checked={value === o.value}
          onClick={() => onChange(o.value)}
          className={cn('rounded-lg border px-3 py-2 text-left text-sm transition-colors', value === o.value ? 'border-primary bg-accent text-accent-foreground' : 'hover:bg-muted')}
        >
          <div className="font-medium">{o.label}</div>
          {o.hint ? <div className="text-xs text-muted-foreground">{o.hint}</div> : null}
        </button>
      ))}
    </div>
  );
}
