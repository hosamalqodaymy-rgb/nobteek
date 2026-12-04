import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PublicLayout, type PublicShared } from '../components/PublicLayout';
import { Pagination } from '../components/SetupForm';

type ClinicEntry = { id: string; display_name: string; city: string; address_landmark: string; booking_url: string };
type Props = { clinics: ClinicEntry[]; search: string; pagination: { previous: string | null; next: string | null } };

export default function PublicDirectory({ clinics, search, pagination }: Props) {
  const { publicDirectoryUrl, links } = usePage<PublicShared>().props;
  const [query, setQuery] = useState(search);
  return <PublicLayout title="دليل العيادات">
    <div className="page-heading">
      <h1>دليل العيادات</h1>
      <p className="muted">اعثر على عيادة معتمدة في نوبتيك واستعرض مواعيدها.</p>
      <a className="nav-link" href={links.login}>دخول فريق العيادة</a>
    </div>
    <form className="secure-form booking-filters" role="search" onSubmit={event => {
      event.preventDefault();
      if (publicDirectoryUrl) router.get(publicDirectoryUrl, query.trim() ? { q: query.trim() } : {});
    }}>
      <div className="account-field"><label htmlFor="public-clinic-search">اسم العيادة أو المنطقة</label>
        <input id="public-clinic-search" type="search" value={query} onChange={event => setQuery(event.target.value)} maxLength={100} />
      </div>
      <button className="btn">بحث</button>
    </form>
    {clinics.length > 0 ? <div className="booking-grid">
      {clinics.map(clinic => <article className="account-card" key={clinic.id}>
        <h2>{clinic.display_name}</h2>
        <p className="muted">{clinic.city} · {clinic.address_landmark}</p>
        <Link className="btn btn--secondary" href={clinic.booking_url}>عرض المواعيد</Link>
      </article>)}
    </div> : <section className="account-card"><p role="status">{search ? 'لا توجد عيادات مطابقة للبحث.' : 'ستظهر العيادات هنا بعد اعتماد بياناتها.'}</p></section>}
    <Pagination value={pagination} />
  </PublicLayout>;
}
