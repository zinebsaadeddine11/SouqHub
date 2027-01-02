import { useState, type FormEvent } from 'react';
import { ApiError, post, type User } from './api';
import { GoogleSignIn } from './GoogleSignIn';
import { useI18n } from './i18n';

type AuthResult = { token: string; user: User };

export function EmailAuth({ register, go, onSuccess }: { register: boolean; go: (path: string) => void; onSuccess: (result: AuthResult) => void }) {
  const { t } = useI18n();
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const [unverified, setUnverified] = useState(false);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError('');
    setMessage('');
    setUnverified(false);
    try {
      if (register) {
        const result = await post<{ delivery: string }>('/auth/register', { name: name.trim(), email: email.trim(), password });
        setMessage(t(result.delivery === 'local_log' ? 'auth.mail_local' : 'auth.verify_sent'));
        setUnverified(true);
      } else {
        onSuccess(await post<AuthResult>('/auth/login', { email: email.trim(), password }));
      }
    } catch (e) {
      if (e instanceof ApiError && e.status === 403) {
        setUnverified(true);
        setError(t('auth.verify_first'));
      } else {
        setError(e instanceof ApiError && e.status === 422 ? t(register ? 'auth.invalid_registration' : 'auth.invalid_login') : t('auth.error'));
      }
    } finally {
      setBusy(false);
    }
  }

  return <div className="email-auth">
    <form onSubmit={submit}>
      {register && <label>{t('auth.name')}<input name="name" autoComplete="name" value={name} onChange={(e) => setName(e.target.value)} required maxLength={100} /></label>}
      <label>{t('auth.email')}<input name="email" type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} required maxLength={255} dir="ltr" /></label>
      <label>{t('auth.password')}<input name="password" type="password" autoComplete={register ? 'new-password' : 'current-password'} value={password} onChange={(e) => setPassword(e.target.value)} required minLength={8} maxLength={72} dir="ltr" /></label>
      {error && <p className="auth-error" role="alert">{error}</p>}
      {message && <p className="auth-message" role="status">{message}</p>}
      <button className="primary" type="submit" disabled={busy}>{busy ? t('auth.wait') : t(register ? 'auth.create' : 'auth.signin')}</button>
    </form>
    {unverified && <button className="auth-action" type="button" onClick={async () => {
      setBusy(true); setError('');
      try { const result = await post<{ delivery: string }>('/auth/verification/resend', { email: email.trim() }); setMessage(t(result.delivery === 'local_log' ? 'auth.mail_local' : 'auth.resend_sent')); }
      catch { setError(t('auth.error')); }
      finally { setBusy(false); }
    }} disabled={busy}>{t('auth.resend')}</button>}
    {!register && <button className="auth-action" type="button" onClick={() => go('/forgot-password')}>{t('auth.forgot')}</button>}
    <div className="auth-divider"><span>{t('auth.or')}</span></div>
    <GoogleSignIn onSuccess={onSuccess} />
    <p className="auth-switch">{t(register ? 'auth.have_account' : 'auth.no_account')} <button type="button" onClick={() => { setError(''); go(register ? '/login' : '/register'); }}>{t(register ? 'auth.signin' : 'auth.create')}</button></p>
  </div>;
}
