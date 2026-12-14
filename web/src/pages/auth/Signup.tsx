import { useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api } from '../../data/api';
import { useSession } from '../../data/session';
import { ApiError, HEARD_FROM, type HeardFrom } from '../../domain/types';
import PageHeader from '../../components/PageHeader';
import PasswordField from '../../components/PasswordField';
import '../client/client.css';

export default function Signup() {
  const nav = useNavigate();
  const { setUser } = useSession();
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [password, setPassword] = useState('');
  const [heardFrom, setHeardFrom] = useState<HeardFrom | ''>('');
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError('');
    if (password.length < 10) return setError('Password must be at least 10 characters.');
    if (!consent) return setError('Please tick the box to agree before you continue.');
    setBusy(true);
    try {
      const u = await api.signup({ name, email, phone: phone || undefined, password, heardFrom: heardFrom || undefined });
      setUser(u);
      nav('/app', { replace: true });
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not create your account. Try again.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="wrap">
      <div className="tse-authcard">
        <PageHeader eyebrow="New client" title="Create account">
          Your first session is 50% off. Pay at the studio.
        </PageHeader>
        <form className="stack" onSubmit={submit} noValidate>
          <div className="field">
            <label htmlFor="name">Full name</label>
            <input id="name" className="input" autoComplete="name" value={name} onChange={(e) => setName(e.target.value)} required />
          </div>
          <div className="field">
            <label htmlFor="email">Email</label>
            <input id="email" className="input" type="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} required />
          </div>
          <div className="field">
            <label htmlFor="phone">Phone (optional)</label>
            <input id="phone" className="input" type="tel" autoComplete="tel" value={phone} onChange={(e) => setPhone(e.target.value)} />
          </div>
          <PasswordField id="password" label="Password" autoComplete="new-password" minLength={10} value={password} onChange={setPassword} describedBy="pw-rule" hint="At least 10 characters." />
          <div className="field">
            <label htmlFor="heard">How did you hear about us? (optional)</label>
            <select id="heard" className="select" value={heardFrom} onChange={(e) => setHeardFrom(e.target.value as HeardFrom | '')}>
              <option value="">Choose one</option>
              {HEARD_FROM.map((h) => (
                <option key={h.value} value={h.value}>
                  {h.label}
                </option>
              ))}
            </select>
          </div>
          <label className="row tse-checkrow">
            <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} />
            <span className="small silver">I agree that The Stretch Effect stores my details to manage my bookings</span>
          </label>
          {error && <p className="error-text" role="alert">{error}</p>}
          <button className="btn btn-red btn-block" type="submit" disabled={busy}>{busy ? 'Creating' : 'Create account'}</button>
        </form>
        <p className="small muted" style={{ marginTop: 'var(--s5)' }}>
          Already have an account? <Link to="/login" className="silver">Sign in</Link>
        </p>
      </div>
    </div>
  );
}
