import { Link, usePage } from '@inertiajs/react';
import { AccountLayout, type Shared } from '../components/AccountLayout';
import { clinicFields, Pagination, SetupForm } from '../components/SetupForm';

type Clinic = {
  id: string; display_name: string; city: string; owner_username: string;
  address_landmark: string; contact_phone: string | null; version: number;
  directory_visible: boolean; directory_url: string | null;
};

export default function PlatformClinics({ clinics, pagination }: {
  clinics: Clinic[]; pagination: { previous: string | null; next: string | null };
}) {
  const { links } = usePage<Shared>().props;
  return <AccountLayout title="إعداد عيادات جديدة">
    <div className="page-heading">
      <div><p className="eyebrow">إدارة المنصة</p><h1>العيادات وحسابات ملاكها</h1>
        <p className="muted">أنشئ العيادة وحساب مالك مستقل، ثم سلّمه رابط تعيين كلمة المرور.</p>
      </div>
      <div className="actions">
        <Link className="btn btn--secondary" href={links.platform}>إدارة وصول الحسابات</Link>
        <Link className="btn btn--secondary" href={links['platform.operations']}>دعم وتدقيق المنصة</Link>
      </div>
    </div>
    <div className="team-grid">
      <section className="account-card"><h2>عيادة جديدة</h2>
        <SetupForm action={links['platform.clinic.create']}
          values={{ display_name: '', city: '', address_landmark: '', contact_phone: '', owner_display_name: '', owner_username: '' }}
          fields={[...clinicFields, { name: 'owner_display_name', label: 'اسم مالك العيادة' }, { name: 'owner_username', label: 'اسم دخول جديد للمالك', hint: 'يبدأ بحرف إنجليزي صغير، ويتكون من ٤ أحرف على الأقل' }]}
          submit="إنشاء العيادة وحساب المالك" reset />
        <p className="auth-help">تحقق من هوية المالك قبل تسليمه الرابط الخاص. إذا فُقد رد الإنشاء، راجع القائمة وإدارة الوصول قبل إعادة المحاولة باسم آخر.</p>
      </section>
      <section className="account-card"><h2>العيادات المسجلة</h2>
        {clinics.length ? <ul className="team-list">
          {clinics.map(clinic => <li key={clinic.id}>
            <div><strong>{clinic.display_name}</strong><p>{clinic.city} · {clinic.address_landmark}</p>
              <p>حساب المالك <bdi>{clinic.owner_username}</bdi>{clinic.contact_phone && <> · <bdi>{clinic.contact_phone}</bdi></>}</p>
              {clinic.directory_url && <><p>{clinic.directory_visible ? 'معتمدة للظهور في الدليل' : 'مخفية من الدليل العام'}</p>
                <SetupForm key={clinic.version} action={clinic.directory_url}
                  values={{ published: !clinic.directory_visible, version: clinic.version }} fields={[]}
                  submit={clinic.directory_visible ? 'إخفاء من الدليل' : 'اعتماد الظهور في الدليل'} />
              </>}
            </div>
          </li>)}
        </ul> : <p className="muted">لا توجد عيادات حتى الآن. ابدأ بإضافة أول عيادة.</p>}
        <Pagination value={pagination} />
      </section>
    </div>
  </AccountLayout>;
}
