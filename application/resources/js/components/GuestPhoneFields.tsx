import { useId, useRef, useState } from 'react';
import { useBookingTransport } from './BookingTransport';

export type PhoneVerificationUrls = { start: string; check: string };

export function GuestPhoneFields({ phone, urls, disabled, onVerified, onBusyChange }: {
  phone: string; urls: PhoneVerificationUrls; disabled: boolean; onVerified: () => void; onBusyChange: (busy: boolean) => void;
}) {
  const transport = useBookingTransport();
  const codeId = useId();
  const [sent, setSent] = useState(false);
  const [code, setCode] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const running = useRef(false);

  async function verify(operation: 'start' | 'check') {
    if (disabled || running.current) return;
    running.current = true;
    setBusy(true);
    onBusyChange(true);
    setError('');
    try {
      const result = await transport.post(urls[operation], {
        contact_phone: phone,
        ...(operation === 'check' ? { code } : {}),
      });
      if (operation === 'start' && result.status === 202 && result.body.sent === true) {
        setSent(true);
      } else if (operation === 'check' && result.status === 200 && result.body.verified === true) {
        onVerified();
      } else {
        const fields = result.body.errors;
        setError(fields && typeof fields === 'object' ? Object.values(fields).flat().join(' · ')
          : String(result.body.message ?? 'تعذّر إتمام التحقق.'));
      }
    } catch {
      setError('تعذّر الاتصال. حاول مرة أخرى عند عودة الاتصال.');
    } finally {
      running.current = false;
      setBusy(false);
      onBusyChange(false);
    }
  }

  return <fieldset className="account-field" disabled={disabled || busy}>
    <legend>التحقق من رقم الهاتف</legend>
    <p className="muted">يُرسل الرقم إلى مزوّد التحقق لإيصال الرمز برسالة نصية.</p>
    <div className="actions">
      <button className="btn btn--secondary" type="button" disabled={!phone.trim()} onClick={() => void verify('start')}>
        {sent ? 'إعادة إرسال الرمز' : 'إرسال رمز التحقق'}
      </button>
    </div>
    {sent && <>
      <label htmlFor={codeId}>الرمز المرسل</label>
      <input id={codeId} type="text" dir="ltr" inputMode="numeric" autoComplete="one-time-code" maxLength={6}
        value={code} onChange={event => setCode(event.target.value.replace(/[٠-٩۰-۹]/g, digit =>
          String('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'.indexOf(digit) % 10)).replace(/[^0-9]/g, ''))} />
      <button className="btn btn--secondary" type="button" disabled={code.length !== 6} onClick={() => void verify('check')}>تأكيد الرقم</button>
    </>}
    {busy && <p role="status">جارٍ التحقق…</p>}
    {error && <p role="alert" className="account-alert account-error">{error}</p>}
  </fieldset>;
}
