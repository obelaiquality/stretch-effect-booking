// Demo payment page (GitHub Pages demo only). It plays the provider's hosted page: no card fields, no money.
import { useEffect, useState } from 'react';
import { Link, Navigate, useNavigate, useParams } from 'react-router-dom';
import { api } from '../../data/api';
import { ApiError } from '../../domain/types';
import ClientFrame from '../../components/ClientFrame';
import ErrorState from '../../components/ErrorState';
import Icon from '../../components/Icon';
import { Skel } from '../../components/Skeleton';
import { money } from './shared';
import './client.css';

type Info = Awaited<ReturnType<NonNullable<typeof api.demoCheckout>>>;

function Inner() {
  const { reference = '' } = useParams();
  const navigate = useNavigate();
  const [info, setInfo] = useState<Info | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let live = true;
    api.demoCheckout!(reference).then(
      (i) => live && setInfo(i),
      (e) => live && setError(e instanceof ApiError ? e.message : 'Could not load this payment.'),
    );
    return () => {
      live = false;
    };
  }, [reference]);

  const choose = async (outcome: 'success' | 'failed') => {
    setBusy(true);
    try {
      const { returnTo } = await api.demoCompleteCheckout!(reference, outcome);
      navigate(returnTo);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Something went wrong. Nothing was charged.');
      setBusy(false);
    }
  };

  const back = info?.kind === 'membership' ? '/app/membership' : '/app/packs';

  return (
    <div className="tse-checkout rise">
      <div className="tse-demo-banner" role="note">
        <Icon name="alert" size={20} />
        <span>Demo payment page. No money moves.</span>
      </div>
      {error && <ErrorState message={error} onRetry={() => window.location.reload()} />}
      {!info && !error && <div className="card" aria-busy="true" aria-label="Loading"><Skel w="50%" h={20} /><Skel w="30%" h={44} style={{ marginTop: 16 }} /></div>}
      {info && (
        <section className="card tse-stack" aria-label="Payment">
          <div>
            <div className="eyebrow">You are paying for</div>
            <h1 className="h2" style={{ margin: '4px 0 0' }}>{info.description}</h1>
            <p className="tse-checkout-amount num" aria-label={`Amount ${money(info.amountZar)}`}>{money(info.amountZar)}</p>
          </div>
          <p className="small silver measure" style={{ margin: 0 }}>
            In the live site, this step is Paystack&apos;s secure payment page, where the card or bank details are entered. This demo never asks for them.
          </p>
          {info.status === 'pending' ? (
            <div className="tse-actions">
              <button type="button" className="btn btn-red" onClick={() => void choose('success')} disabled={busy}>Pay {money(info.amountZar)}</button>
              <button type="button" className="btn btn-ghost" onClick={() => void choose('failed')} disabled={busy}>Simulate a declined card</button>
            </div>
          ) : (
            <p className="small" role="status">This payment is already {info.status === 'success' ? 'paid' : 'declined'}.</p>
          )}
          <Link to={back} className="btn btn-quiet" style={{ justifySelf: 'start' }}>
            {info.status === 'pending' ? 'Cancel and go back' : 'Back'}
          </Link>
        </section>
      )}
    </div>
  );
}

export default function DemoCheckout() {
  // Real payments never come here: the live server sends the browser to the provider's page.
  if (api.mode !== 'demo' || !api.demoCheckout) return <Navigate to="/app/packs" replace />;
  return (
    <ClientFrame>
      <Inner />
    </ClientFrame>
  );
}
