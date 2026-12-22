import { AlertCircle, CheckCircle2, Loader2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useAuth } from '@/auth/session';
import { AuthLayout } from '@/components/auth-layout';
import { PasswordInput } from '@/components/password-input';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { describeError } from '@/lib/api';

const backToSignIn = (
  <Link to="/login" className="font-medium text-primary hover:underline">
    Back to sign in
  </Link>
);

/** "Forgot password": asks for the email and sends a one-time link. */
export function ForgotPasswordPage() {
  const { client } = useAuth();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  const submit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const email = String(new FormData(e.currentTarget).get('email') ?? '').trim();
    if (!email) {
      setError('Enter the email you sign in with.');
      return;
    }
    setBusy(true);
    setError(null);
    try {
      setDone((await client.forgotPassword(email)).message);
    } catch (err) {
      setError(describeError(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <AuthLayout title="Forgot your password?" subtitle="We'll email you a link to choose a new one." footer={backToSignIn}>
      {done ? (
        <Alert>
          <CheckCircle2 />
          <AlertDescription>{done}</AlertDescription>
        </Alert>
      ) : (
        <form onSubmit={submit} className="space-y-4" noValidate>
          <div className="space-y-2">
            <Label htmlFor="email">Email</Label>
            <Input id="email" name="email" type="email" autoComplete="username" placeholder="you@business.co.zw" autoFocus />
          </div>
          {error ? (
            <Alert variant="destructive">
              <AlertCircle />
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          ) : null}
          <Button type="submit" className="w-full" disabled={busy}>
            {busy ? <Loader2 className="animate-spin" /> : null}
            Send reset link
          </Button>
          <p className="text-xs text-muted-foreground">Cashiers: ask your manager to reset your till PIN.</p>
        </form>
      )}
    </AuthLayout>
  );
}

/** Opened from an emailed link: choose a new password. */
export function ResetPasswordPage() {
  const { client } = useAuth();
  const [params] = useSearchParams();
  const token = params.get('token') ?? '';
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);

  const submit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const form = new FormData(e.currentTarget);
    const password = String(form.get('password') ?? '');
    if (password.length < 10) {
      setError('Use at least 10 characters.');
      return;
    }
    if (password !== String(form.get('confirm') ?? '')) {
      setError('The two passwords are not the same.');
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await client.resetPassword(token, password);
      setDone(true);
    } catch (err) {
      setError(describeError(err));
    } finally {
      setBusy(false);
    }
  };

  if (!token || done) {
    return (
      <AuthLayout
        title={done ? 'Password changed' : 'This link is not complete'}
        subtitle={done ? 'Every device was signed out. Sign in with your new password.' : 'Open the link from your email again, or ask for a new one.'}
      >
        <Button asChild className="w-full">
          <Link to={done ? '/login' : '/forgot-password'}>{done ? 'Sign in' : 'Ask for a new link'}</Link>
        </Button>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout title="Choose a new password" subtitle="At least 10 characters. A short sentence is easy to remember." footer={backToSignIn}>
      <form onSubmit={submit} className="space-y-4" noValidate>
        <div className="space-y-2">
          <Label htmlFor="password">New password</Label>
          <PasswordInput id="password" name="password" autoComplete="new-password" autoFocus />
        </div>
        <div className="space-y-2">
          <Label htmlFor="confirm">Type it again</Label>
          <PasswordInput id="confirm" name="confirm" autoComplete="new-password" />
        </div>
        {error ? (
          <Alert variant="destructive">
            <AlertCircle />
            <AlertDescription>
              {error} {error.includes('expired') ? <Link to="/forgot-password" className="font-medium underline">Ask for a new link</Link> : null}
            </AlertDescription>
          </Alert>
        ) : null}
        <Button type="submit" className="w-full" disabled={busy}>
          {busy ? <Loader2 className="animate-spin" /> : null}
          Save new password
        </Button>
      </form>
    </AuthLayout>
  );
}
