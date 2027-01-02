import { useState, type FormEvent } from 'react';
import { post } from './api';
import { useI18n } from './i18n';

export function PasswordRecovery({ reset, go }: { reset: boolean; go: (path: string) => void }) {
  const { t } = useI18n();
  const query = new URLSearchParams(location.search);
  const [email, setEmail] = useState(query.get('email') || '');
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); setBusy(true); setError(''); setMessage('');
    try {
      if (reset) {
        await post('/auth/reset-password', { email: email.trim(), token: query.get('token') || '', password, password_confirmation: confirmation });
        setMessage(t('auth.reset_success'));
      } else {
        const result = await post<{ delivery: string }>('/auth/forgot-password', { email: email.trim() });
        setMessage(t(result.delivery === 'local_log' ? 'auth.mail_local' : 'auth.reset_sent'));
      }
    } catch { setError(t(reset ? 'auth.reset_error' : 'auth.error')); }
    finally { setBusy(false); }
  }
  return <div className="email-auth">
    <form onSubmit={submit}>
      <label>{t('auth.email')}<input type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} required maxLength={255} dir="ltr" /></label>
      {reset && <><label>{t('auth.new_password')}<input type="password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} required minLength={8} maxLength={72} dir="ltr" /></label><label>{t('auth.confirm_password')}<input type="password" autoComplete="new-password" value={confirmation} onChange={(e) => setConfirmation(e.target.value)} required minLength={8} maxLength={72} dir="ltr" /></label></>}
      {error && <p className="auth-error" role="alert">{error}</p>}
      {message && <p className="auth-message" role="status">{message}</p>}
      <button className="primary" disabled={busy} type="submit">{busy ? t('auth.wait') : t(reset ? 'auth.reset_submit' : 'auth.send_link')}</button>
    </form>
    <button className="auth-action" type="button" onClick={() => go('/login')}>{t('auth.signin')}</button>
  </div>;
}
