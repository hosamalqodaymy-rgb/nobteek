import { usePage } from '@inertiajs/react';
import { PublicLayout, type PublicShared } from '../components/PublicLayout';
import { BookingRequestForm, type BookingOption } from '../components/BookingForms';
import type { PhoneVerificationUrls } from '../components/GuestPhoneFields';
export default function PublicBooking() {
  const { clinic, sessions, request_url, accepts_requests = true, phone_verification } = usePage<PublicShared & {
    clinic: { display_name: string; city: string; address_landmark: string; contact_phone: string | null };
    sessions: BookingOption[]; request_url: string; accepts_requests?: boolean; phone_verification?: PhoneVerificationUrls | null;
  }>().props;
  return <PublicLayout title="طلب حجز" narrow>
    <div className="page-heading"><p className="eyebrow">طلب حجز لدى العيادة</p><h1>{clinic.display_name}</h1><p className="muted">{clinic.city} · {clinic.address_landmark}</p>{clinic.contact_phone && <p>تواصل العيادة: <a href={`tel:${clinic.contact_phone}`} dir="ltr">{clinic.contact_phone}</a></p>}</div>
    <section className="account-card"><h2>اختر نافذة وصول مناسبة</h2>
      {accepts_requests && sessions.length > 0 ? <>
        <p>ترسل بياناتك لهذه العيادة لمراجعة الطلب. لا تكتب تشخيصًا أو تفاصيل طبية.</p>
        <BookingRequestForm sessions={sessions} url={request_url} phoneVerification={phone_verification} />
      </> : <p className="account-alert account-warning" role="status">
        {accepts_requests ? 'لا توجد نوافذ وصول متاحة حاليًا. تواصل مع العيادة.' : 'الحجز الإلكتروني غير متاح حاليًا. تواصل مع العيادة.'}
      </p>}
    </section>
  </PublicLayout>;
}
