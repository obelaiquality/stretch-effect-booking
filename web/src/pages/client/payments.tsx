// Shared pieces for the client payment pages: the return notice (?payment=success|pending|failed).
import type { ReactNode } from 'react';
import Icon from '../../components/Icon';

export type PaymentReturn = 'success' | 'pending' | 'failed';

export function parseReturn(raw: string | null): PaymentReturn | null {
  return raw === 'success' || raw === 'pending' || raw === 'failed' ? raw : null;
}

/** Status message after the payment page sends the browser back. Text carries the meaning, colour only the border. */
export function ReturnNotice({ kind, children, action }: { kind: PaymentReturn; children: ReactNode; action?: ReactNode }) {
  const label = kind === 'success' ? 'Payment received' : kind === 'pending' ? 'Waiting for the bank' : 'Payment did not go through';
  return (
    <div className={`tse-notice tse-notice-${kind}`} role={kind === 'failed' ? 'alert' : 'status'}>
      <Icon name={kind === 'success' ? 'check' : kind === 'pending' ? 'clock' : 'alert'} size={20} />
      <div className="tse-notice-body">
        <strong>{label}</strong>
        <p className="small silver">{children}</p>
      </div>
      {action}
    </div>
  );
}
