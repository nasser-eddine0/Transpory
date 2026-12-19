import { useCallback, useEffect, useState } from "react";
import api from "../../api/axios";
import PanelCard from "../../components/ui/PanelCard";
import SectionHeader from "../../components/ui/SectionHeader";
import { landingCopy, leadStatuses } from "./landingCopy";

const mailtoAddress = (email) => encodeURIComponent(email).replace(/%40/gi, "@");

function DemoRequests({ lang = "en" }) {
  const copy = landingCopy[lang] || landingCopy.en;
  const [filters, setFilters] = useState({ search: "", status: "", city: "" });
  const [applied, setApplied] = useState({});
  const [page, setPage] = useState(1);
  const [result, setResult] = useState({ data: [], current_page: 1, last_page: 1, total: 0 });
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(false);
  const [selected, setSelected] = useState(null);
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError(false);
    try {
      const params = Object.fromEntries(Object.entries(applied).filter(([, value]) => value !== "" && value !== null && value !== undefined));
      const response = await api.get("/super-admin/demo-requests", { params: { ...params, page, per_page: 20 } });
      setResult(response.data);
    } catch {
      setError(true);
    } finally {
      setLoading(false);
    }
  }, [applied, page]);

  useEffect(() => { load(); }, [load]);

  const openLead = async (id) => {
    setNotice("");
    try {
      const response = await api.get(`/super-admin/demo-requests/${id}`);
      setSelected(response.data.data);
    } catch {
      setNotice(copy.updateFailed);
    }
  };

  const updateStatus = async (status) => {
    if (!selected) return;
    setSaving(true);
    setNotice("");
    try {
      const response = await api.patch(`/super-admin/demo-requests/${selected.id}/status`, { status });
      setSelected(response.data.data);
      setNotice(copy.updated);
      await load();
    } catch {
      setNotice(copy.updateFailed);
    } finally {
      setSaving(false);
    }
  };

  const apply = (event) => { event.preventDefault(); setPage(1); setApplied({ ...filters }); };
  const reset = () => { const empty = { search: "", status: "", city: "" }; setFilters(empty); setApplied({}); setPage(1); };
  const statusLabel = (status) => copy[status] || status;

  return (
    <div className="space-y-6" dir={lang === "ar" ? "rtl" : "ltr"}>
      <SectionHeader eyebrow="TRANSPORY" title={copy.demoRequests} />
      <PanelCard>
        <form onSubmit={apply} className="grid gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(220px,1fr)_160px_150px_150px_150px_auto_auto]">
          <input aria-label={copy.search} placeholder={copy.search} value={filters.search} onChange={(event) => setFilters({ ...filters, search: event.target.value })} className="app-input" maxLength={100} />
          <select aria-label={copy.status} value={filters.status} onChange={(event) => setFilters({ ...filters, status: event.target.value })} className="app-input"><option value="">{copy.status}</option>{leadStatuses.map((status) => <option key={status} value={status}>{statusLabel(status)}</option>)}</select>
          <input aria-label={copy.city} placeholder={copy.city} value={filters.city} onChange={(event) => setFilters({ ...filters, city: event.target.value })} className="app-input" maxLength={40} />
          <input aria-label={copy.dateFrom} type="date" value={filters.date_from || ""} onChange={(event) => setFilters({ ...filters, date_from: event.target.value })} className="app-input" />
          <input aria-label={copy.dateTo} type="date" value={filters.date_to || ""} onChange={(event) => setFilters({ ...filters, date_to: event.target.value })} className="app-input" />
          <button className="rounded-2xl bg-accent px-4 py-2 font-bold text-slate-950" type="submit">{copy.apply}</button>
          <button className="rounded-2xl border border-line px-4 py-2 font-bold text-muted" type="button" onClick={reset}>{copy.reset}</button>
        </form>
      </PanelCard>
      {error && <div role="alert" className="flex justify-between rounded-2xl bg-rose-50 p-4 text-rose-800">{copy.updateFailed}<button type="button" onClick={load} className="font-bold underline">{copy.retry}</button></div>}
      <PanelCard className="overflow-x-auto !p-0">
        <table className="w-full min-w-[850px] text-left text-sm">
          <thead className="bg-card-soft text-xs uppercase text-muted"><tr>{[copy.school, copy.city, copy.email, copy.fleet, copy.status, copy.received, copy.action].map((label) => <th key={label} className="px-4 py-3">{label}</th>)}</tr></thead>
          <tbody>{result.data.map((lead) => <tr key={lead.id} className="border-t border-line"><td className="px-4 py-3 font-bold">{lead.school_name}</td><td className="px-4 py-3">{lead.city}</td><td className="px-4 py-3"><a href={`mailto:${mailtoAddress(lead.email)}`} className="text-sky-700 underline">{lead.email}</a></td><td className="px-4 py-3">{lead.fleet_size}</td><td className="px-4 py-3">{statusLabel(lead.status)}</td><td className="px-4 py-3">{new Intl.DateTimeFormat(lang, { dateStyle: "medium", timeStyle: "short", timeZone: "UTC" }).format(new Date(lead.created_at))}</td><td className="px-4 py-3"><button type="button" onClick={() => openLead(lead.id)} className="font-bold text-sky-700 underline">{copy.view}</button></td></tr>)}
            {!loading && result.data.length === 0 && <tr><td className="px-4 py-8 text-center text-muted" colSpan="7">{copy.noLeads}</td></tr>}
            {loading && <tr><td className="px-4 py-8 text-center text-muted" colSpan="7">{copy.loading}</td></tr>}
          </tbody>
        </table>
        <div className="flex items-center justify-between gap-3 border-t border-line p-4 text-sm">
          <span>{copy.page} {result.current_page} {copy.of} {result.last_page} · {result.total}</span>
          <div className="flex gap-2"><button type="button" disabled={page <= 1 || loading} onClick={() => setPage((value) => value - 1)} className="rounded-xl border border-line px-3 py-2 disabled:opacity-40">{copy.previous}</button><button type="button" disabled={page >= result.last_page || loading} onClick={() => setPage((value) => value + 1)} className="rounded-xl border border-line px-3 py-2 disabled:opacity-40">{copy.next}</button></div>
        </div>
      </PanelCard>
      {selected && <div role="presentation" className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/55 p-4" onMouseDown={(event) => { if (event.target === event.currentTarget) setSelected(null); }}>
        <section role="dialog" aria-modal="true" aria-label={copy.leadDetails} className="app-panel w-full max-w-lg space-y-5 p-6">
          <div className="flex items-center justify-between"><h3 className="text-xl font-extrabold">{copy.leadDetails}</h3><button type="button" onClick={() => setSelected(null)} className="rounded-xl border border-line px-3 py-2">{copy.close}</button></div>
          <dl className="grid grid-cols-[auto_1fr] gap-3 text-sm"><dt className="font-bold">{copy.school}</dt><dd>{selected.school_name}</dd><dt className="font-bold">{copy.city}</dt><dd>{selected.city}</dd><dt className="font-bold">{copy.email}</dt><dd><a className="text-sky-700 underline" href={`mailto:${mailtoAddress(selected.email)}`}>{selected.email}</a></dd><dt className="font-bold">{copy.fleet}</dt><dd>{selected.fleet_size}</dd></dl>
          <label className="block text-sm font-bold">{copy.status}<select disabled={saving} value={selected.status} onChange={(event) => updateStatus(event.target.value)} className="app-input mt-2">{leadStatuses.map((status) => <option key={status} value={status}>{statusLabel(status)}</option>)}</select></label>
          {notice && <p role="status" className="text-sm text-muted">{notice}</p>}
        </section>
      </div>}
    </div>
  );
}

export default DemoRequests;
