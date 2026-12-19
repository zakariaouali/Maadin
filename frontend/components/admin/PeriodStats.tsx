"use client";

import { useEffect, useState } from "react";
import { useTranslations } from "next-intl";
import { Area, AreaChart, Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { Link } from "@/i18n/navigation";
import api, { apiErrorMessage } from "@/lib/api";
import { Alert, Spinner } from "@/components/ui";
import { RoleName } from "@/components/ui/RoleName";
import { formatDate, formatPrice } from "@/lib/i18n-helpers";
import { whatsappUrl } from "@/lib/phone";

interface Period {
  sales: { orders: number; value: number; collected: number; average: number };
  signups: { customers: number; sellers: number };
  previous: { orders: number; value: number; signups: number };
  series: { date: string; orders: number; value: number; customers: number; sellers: number }[];
  best_products: { product_id: number; name: string; store: string | null; units: number; value: number }[];
  latest_signups: { id: number; name: string; role: string; phone: string | null; created_at: string }[];
}

const card = "bg-white border border-stone/10 rounded-xl p-4 sm:p-5";
const axis = { fontSize: 11, fill: "#8b8378" };

/** How much higher or lower than the period before. Nothing when there is nothing to compare with. */
function Change({ now, before, label }: { now: number; before: number; label: string }) {
  if (!before) return null;
  const percent = Math.round(((now - before) / before) * 100);
  return (
    <p className={`text-[11px] mt-1 font-medium ${percent >= 0 ? "text-green-700" : "text-henna"}`}>
      <span dir="ltr">{percent > 0 ? "+" : ""}{percent}%</span> <span className="font-normal text-stone">{label}</span>
    </p>
  );
}

export function PeriodStats() {
  const t = useTranslations("stats");
  const tu = useTranslations("ui");
  const [days, setDays] = useState(30);
  const [data, setData] = useState<Period | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    let alive = true;
    api.get("/admin/analytics/period", { params: { days } })
      .then(({ data }) => { if (alive) { setData(data); setError(""); } })
      .catch((e) => { if (alive) setError(apiErrorMessage(e, tu("failedLoad"))); });
    return () => { alive = false; };
  }, [days, tu]);

  // "2026-12-19" -> "19/12", "2026-12" -> "12/26"
  const tick = (d: string) => (d.length > 7 ? `${d.slice(8)}/${d.slice(5, 7)}` : `${d.slice(5)}/${d.slice(2, 4)}`);
  const signups = data ? data.signups.customers + data.signups.sellers : 0;

  return (
    <section className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-display text-lg text-ink">{t("title")}</h2>
        <div className="flex gap-1 bg-white border border-stone/10 rounded-lg p-1">
          {[7, 30, 90, 365].map((d) => (
            <button key={d} onClick={() => setDays(d)} aria-pressed={days === d}
              className={`px-3 py-1.5 rounded-md text-xs transition-colors ${days === d ? "bg-gold/20 text-gold-deep font-semibold" : "text-stone hover:text-ink"}`}>
              {t(`d${d}`)}
            </button>
          ))}
        </div>
      </div>

      {error && <Alert type="error">{error}</Alert>}
      {!data ? (!error && <div className="flex justify-center py-10"><Spinner size="lg" /></div>) : (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div className={card}>
              <p className="text-xs text-stone">{t("sales")}</p>
              <p className="text-2xl font-semibold text-ink mt-1">{formatPrice(data.sales.value)}</p>
              <p className="text-[11px] text-stone mt-0.5">{t("collected", { amount: formatPrice(data.sales.collected) })}</p>
              <Change now={data.sales.value} before={data.previous.value} label={t("vsBefore")} />
            </div>
            <div className={card}>
              <p className="text-xs text-stone">{t("orders")}</p>
              <p className="text-2xl font-semibold text-ink mt-1">{data.sales.orders}</p>
              <p className="text-[11px] text-stone mt-0.5">{t("average", { amount: formatPrice(data.sales.average) })}</p>
              <Change now={data.sales.orders} before={data.previous.orders} label={t("vsBefore")} />
            </div>
            <div className={card}>
              <p className="text-xs text-stone">{t("signups")}</p>
              <p className="text-2xl font-semibold text-ink mt-1">{signups}</p>
              <p className="text-[11px] text-stone mt-0.5">{t("split", data.signups)}</p>
              <Change now={signups} before={data.previous.signups} label={t("vsBefore")} />
            </div>
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-2 gap-3">
            <div className={card}>
              <h3 className="font-semibold text-sm text-ink mb-3">{t("salesChart")}</h3>
              <div dir="ltr">
                <ResponsiveContainer width="100%" height={190}>
                  <AreaChart data={data.series}>
                    <CartesianGrid strokeDasharray="3 3" stroke="#f0ebe0" />
                    <XAxis dataKey="date" tickFormatter={tick} tick={axis} minTickGap={16} />
                    <YAxis tick={axis} width={44} />
                    <Tooltip labelFormatter={(d) => tick(String(d))} formatter={(v) => [formatPrice(Number(v)), t("sales")]} />
                    <Area type="monotone" dataKey="value" stroke="#c9a227" strokeWidth={2} fill="#c9a227" fillOpacity={0.15} />
                  </AreaChart>
                </ResponsiveContainer>
              </div>
            </div>
            <div className={card}>
              <h3 className="font-semibold text-sm text-ink mb-3">{t("signupChart")}</h3>
              <div dir="ltr">
                <ResponsiveContainer width="100%" height={190}>
                  <BarChart data={data.series}>
                    <CartesianGrid strokeDasharray="3 3" stroke="#f0ebe0" />
                    <XAxis dataKey="date" tickFormatter={tick} tick={axis} minTickGap={16} />
                    <YAxis tick={axis} width={28} allowDecimals={false} />
                    <Tooltip labelFormatter={(d) => tick(String(d))} />
                    <Bar dataKey="customers" stackId="a" fill="#1f1b16" name={t("customers")} />
                    <Bar dataKey="sellers" stackId="a" fill="#c9a227" name={t("sellers")} />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            </div>
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-2 gap-3 items-start">
            <div className={card}>
              <h3 className="font-semibold text-sm text-ink mb-3">{t("best")}</h3>
              {data.best_products.length === 0 ? <p className="text-sm text-stone py-4 text-center">{t("noSales")}</p> : (
                <ol className="space-y-3">
                  {data.best_products.map((p, i) => (
                    <li key={p.product_id} className="flex items-start gap-3">
                      <span className="w-5 text-xs text-stone pt-0.5">{i + 1}</span>
                      <div className="flex-1 min-w-0">
                        <div className="flex justify-between gap-2 text-sm">
                          <span className="text-ink truncate" dir="auto">{p.name}</span>
                          <span className="font-semibold text-ink shrink-0">{t("units", { count: p.units })}</span>
                        </div>
                        <div className="h-1.5 bg-sand rounded-full mt-1 overflow-hidden">
                          <div className="h-full bg-gold rounded-full" style={{ width: `${(p.units / data.best_products[0].units) * 100}%` }} />
                        </div>
                        <p className="text-[11px] text-stone mt-1">{[p.store, formatPrice(p.value)].filter(Boolean).join(" · ")}</p>
                      </div>
                    </li>
                  ))}
                </ol>
              )}
            </div>

            <div className={card}>
              <h3 className="font-semibold text-sm text-ink mb-3">{t("latest")}</h3>
              {data.latest_signups.length === 0 ? <p className="text-sm text-stone py-4 text-center">{t("noSignups")}</p> : (
                <ul className="divide-y divide-stone/10">
                  {data.latest_signups.map((u) => {
                    const wa = u.phone ? whatsappUrl(u.phone) : null;
                    return (
                      <li key={u.id} className="flex items-center gap-3 py-2">
                        <div className="flex-1 min-w-0">
                          <Link href={`/admin/users/${u.id}`} className="text-sm font-medium text-ink hover:text-gold-deep hover:underline" dir="auto">{u.name}</Link>
                          <p className="text-[11px] text-stone"><RoleName role={u.role} /> · {formatDate(u.created_at)}</p>
                        </div>
                        {wa && <a href={wa} target="_blank" rel="noopener noreferrer" className="text-xs border border-green-600/40 bg-green-50 text-green-800 rounded-md px-2.5 py-1.5 shrink-0">WhatsApp</a>}
                      </li>
                    );
                  })}
                </ul>
              )}
            </div>
          </div>
        </>
      )}
    </section>
  );
}
