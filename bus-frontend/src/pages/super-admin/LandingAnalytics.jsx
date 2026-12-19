import { useCallback, useEffect, useMemo, useState } from "react";
import api from "../../api/axios";
import ChartCard from "../../components/ui/ChartCard";
import PanelCard from "../../components/ui/PanelCard";
import SectionHeader from "../../components/ui/SectionHeader";
import { landingCopy } from "./landingCopy";

function finiteConversion(value, pageViews) {
  if (value === null || value === undefined || pageViews === null || pageViews === undefined) return null;

  const numericValue = Number(value);
  const numericPageViews = Number(pageViews);
  if (!Number.isFinite(numericValue) || !Number.isFinite(numericPageViews) || numericPageViews <= 0) return null;

  return numericValue;
}

function LandingAnalytics({ lang = "en" }) {
  const copy = landingCopy[lang] || landingCopy.en;
  const [range, setRange] = useState("7d");
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(false);
    try {
      const response = await api.get("/super-admin/landing/analytics", { params: { range } });
      setData(response.data);
    } catch {
      setError(true);
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [range]);

  useEffect(() => { load(); }, [load]);

  const chart = useMemo(() => ({
    categories: (data?.trend || []).map((point) => point.date?.slice(0, 13)?.replace("T", " ") || ""),
    series: [{ data: (data?.trend || []).map((point) => point.count) }],
  }), [data]);

  const metric = (value) => {
    if (value === null || value === undefined) return copy.visitsUnavailable;
    const numericValue = Number(value);
    return Number.isFinite(numericValue) ? new Intl.NumberFormat(lang || "en").format(numericValue) : copy.visitsUnavailable;
  };
  const conversion = finiteConversion(data?.metrics?.demoRequestsPerPageView, data?.metrics?.pageViews);
  const cards = [
    [copy.pageViews, data?.metrics?.pageViews, copy.sampled, false],
    [copy.visits, data?.metrics?.visits, copy.visitsHelp, false],
    [copy.demoLeads, data?.metrics?.demoRequests, "", false],
    [copy.perPageView, conversion, copy.requestsHelp, true],
  ];

  const breakdown = (title, rows, key) => (
    <PanelCard className="min-w-0">
      <h3 className="mb-4 text-lg font-extrabold">{title}</h3>
      {rows?.length ? <ul className="space-y-3">{rows.slice(0, 8).map((row, index) => <li key={`${row[key]}-${index}`} className="flex justify-between gap-3 text-sm"><span className="truncate text-muted">{row[key] || copy.other}</span><strong>{metric(row.count)}</strong></li>)}</ul> : <p className="text-sm text-muted">{copy.empty}</p>}
    </PanelCard>
  );

  return (
    <div className="space-y-6" dir={lang === "ar" ? "rtl" : "ltr"}>
      <SectionHeader eyebrow="TRANSPORY" title={copy.overview} description={copy.description} action={
        <div className="flex gap-2" role="group" aria-label="Analytics range">
          {[["today", copy.today], ["7d", copy.sevenDays], ["30d", copy.thirtyDays]].map(([key, label]) => <button key={key} type="button" onClick={() => setRange(key)} aria-pressed={range === key} className={`rounded-full border px-4 py-2 text-sm font-bold ${range === key ? "border-accent bg-accent text-slate-950" : "border-line bg-white text-muted"}`}>{label}</button>)}
        </div>
      } />
      {loading && <p role="status" className="text-sm font-semibold text-muted">{copy.loading}</p>}
      {data?.analyticsStatus === "stale" && <p role="status" className="rounded-2xl bg-amber-50 p-4 text-sm font-semibold text-amber-800">{copy.stale}</p>}
      {(error || data?.analyticsStatus === "unavailable") && <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-rose-50 p-4 text-sm text-rose-800"><span>{copy.unavailable}</span><button type="button" onClick={load} className="font-bold underline">{copy.retry}</button></div>}
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {cards.map(([label, value, helper, percentage]) => <PanelCard key={label}><p className="text-sm font-bold text-muted">{label}</p><p className="mt-2 text-3xl font-extrabold text-main">{loading ? "…" : `${metric(value)}${percentage && value !== null ? "%" : ""}`}</p>{helper && <p className="mt-2 text-xs leading-5 text-muted">{helper}</p>}</PanelCard>)}
      </div>
      {data?.sampleInterval > 1 && <p className="text-xs text-muted">{copy.sampled}</p>}
      <ChartCard title={copy.trend} tone="line" categories={chart.categories} series={chart.series} seriesLabels={[copy.pageViews]} />
      {data?.analyticsStatus !== "unavailable" && !loading && <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        {breakdown(copy.paths, data?.paths, "path")}
        {breakdown(copy.countries, data?.countries, "country")}
        {breakdown(copy.devices, data?.devices, "device")}
        {breakdown(copy.referrers, data?.referrers, "referrer")}
        {breakdown(copy.languages, data?.languages?.map((row) => ({ language: row.language, count: row.count })), "language")}
      </div>}
    </div>
  );
}

export default LandingAnalytics;
