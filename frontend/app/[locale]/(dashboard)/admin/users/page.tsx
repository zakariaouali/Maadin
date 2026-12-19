"use client";

import { useEffect, useState } from "react";
import { Pager } from "@/components/ui/Pager";
import { useTranslations } from "next-intl";
import { Link } from "@/i18n/navigation";
import api, { apiErrorMessage } from "@/lib/api";
import { Alert, Badge, Button, PageHeader, Spinner } from "@/components/ui";
import { formatDate } from "@/lib/i18n-helpers";
import { RoleName } from "@/components/ui/RoleName";
import { useAuth } from "@/lib/auth-context";
import { can } from "@/lib/permissions";

interface User {
  id: number; name: string; email: string; phone?: string;
  role: string; status: string; created_at: string; last_login_at?: string;
}
type StatusTab = "all" | "active" | "suspended" | "banned";
type RoleFilter = "all" | "customer" | "seller";
const SV: Record<string, "success"|"warning"|"danger"|"default"> = { active:"success", suspended:"warning", banned:"danger" };

export default function AdminUsersPage() {
  const tu = useTranslations("ui");
  const t = useTranslations("admin");
  const { user: me } = useAuth();
  const mayChange = can(me, "users.manage");
  const [users, setUsers] = useState<User[]>([]);
  const [pg, setPg] = useState({ page: 1, last: 1, total: 0 });
  const [loading, setLoading] = useState(true);
  const [st, setSt] = useState<StatusTab>("all");
  const [rf, setRf] = useState<RoleFilter>("all");
  const [search, setSearch] = useState("");
  const [acting, setActing] = useState<number|null>(null);
  const [success, setSuccess] = useState("");
  const [error, setError] = useState("");

  const load = async (s: StatusTab, r: RoleFilter, q: string, page = 1) => {
    setLoading(true);
    const p: Record<string,string> = {};
    if (s !== "all") p.status = s;
    if (r !== "all") p.role = r;
    if (q) p.search = q;
    p.page = String(page);
    try { const { data } = await api.get("/admin/users", { params: p }); setUsers(data.data ?? data); setPg({ page: data.current_page ?? 1, last: data.last_page ?? 1, total: data.total ?? 0 }); } catch { setError(tu("failedLoad")); }
    setLoading(false);
  };
  useEffect(() => { load("all","all",""); }, []);

  const updateStatus = async (id: number, status: string) => {
    setActing(id); setError(""); setSuccess("");
    try {
      await api.put(`/admin/users/${id}/status`, { status });
      setSuccess(t("statusUpdated")); load(st, rf, search);
    } catch (e) { setError(apiErrorMessage(e, t("failedAction"))); }
    setActing(null);
  };

  const stTabs: {key:StatusTab;label:string}[] = [{key:"all",label:t("all")},{key:"active",label:t("active")},{key:"suspended",label:t("suspended")},{key:"banned",label:t("banned")}];
  const rfTabs: {key:RoleFilter;label:string}[] = [{key:"all",label:t("all")},{key:"customer",label:t("customer")},{key:"seller",label:t("seller")}];
  const cls = (a: boolean) => "px-3 py-1.5 rounded-sm text-sm transition-colors " + (a ? "bg-white text-ink shadow-sm font-medium" : "text-stone hover:text-ink");

  return (
    <div className="max-w-5xl space-y-4">
      <PageHeader title={t("users")} />
      {error && <Alert type="error">{error}</Alert>}
      {success && <Alert type="success">{success}</Alert>}
      <div className="flex flex-wrap gap-3">
        <div className="flex gap-1 bg-sand rounded-sm p-1">
          {stTabs.map(tb => <button key={tb.key} onClick={() => { setSt(tb.key); load(tb.key,rf,search); }} className={cls(st===tb.key)}>{tb.label}</button>)}
        </div>
        <div className="flex gap-1 bg-sand rounded-sm p-1">
          {rfTabs.map(tb => <button key={tb.key} onClick={() => { setRf(tb.key); load(st,tb.key,search); }} className={cls(rf===tb.key)}>{tb.label}</button>)}
        </div>
      </div>
      <form onSubmit={(e) => { e.preventDefault(); load(st,rf,search); }} className="flex gap-2">
        <input value={search} onChange={e => setSearch(e.target.value)} placeholder={t("searchUsers")}
          className="border border-stone/30 rounded-sm px-3 py-2 text-sm outline-none focus:border-gold-deep flex-1 max-w-xs" />
        <Button type="submit" variant="secondary" size="sm">{tu("search")}</Button>
      </form>
      {loading ? <div className="flex justify-center py-16"><Spinner size="lg" /></div>
      : users.length === 0 ? <p className="text-stone text-sm py-8 text-center">{t("noUsers")}</p>
      : (
        <div className="bg-white border border-stone/20 rounded-sm divide-y divide-stone/10">
          {users.map(u => (
            <div key={u.id} className="px-4 py-3.5">
              <div className="flex items-start gap-3">
                <div className="w-9 h-9 rounded-full bg-sand-dark flex items-center justify-center text-stone font-semibold text-sm shrink-0 mt-0.5">
                  {u.name.charAt(0).toUpperCase()}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <Link href={`/admin/users/${u.id}`} className="text-sm font-medium text-ink hover:text-gold-deep hover:underline">{u.name}</Link>
                    <Badge variant={u.role==="seller"?"gold":"default"} ><RoleName role={u.role} /></Badge>
                    <Badge variant={SV[u.status]??"default"}>{u.status}</Badge>
                  </div>
                  <p className="text-xs text-stone truncate mt-0.5">{u.email}</p>
                  {u.last_login_at && <p className="text-xs text-stone/60 mt-0.5">{t("lastLogin")}: {formatDate(u.last_login_at)}</p>}
                </div>
              </div>
              {mayChange && u.role !== "admin" && u.role !== "supervisor" && (
              <div className="flex flex-wrap gap-1.5 mt-2 ms-12">
                {u.status!=="active" && <Button size="sm" variant="primary" loading={acting===u.id} onClick={() => updateStatus(u.id,"active")}>{t("activate")}</Button>}
                {u.status==="active" && <Button size="sm" variant="secondary" loading={acting===u.id} onClick={() => updateStatus(u.id,"suspended")}>{t("suspend")}</Button>}
                {u.status!=="banned" && <Button size="sm" variant="danger" loading={acting===u.id} onClick={() => { if(window.confirm(t("banConfirm"))) updateStatus(u.id,"banned"); }}>{t("ban")}</Button>}
              </div>
              )}
            </div>
          ))}
        </div>
      )}
      <Pager page={pg.page} lastPage={pg.last} total={pg.total} onChange={(p) => load(st, rf, search, p)} />
    </div>
  );
}
