"use client";

import { useEffect, useState } from "react";
import { useLocale, useTranslations } from "next-intl";
import api, { apiErrorMessage } from "@/lib/api";
import { Alert, Badge, Button, Modal, PageHeader, Spinner } from "@/components/ui";
import { formatDateTime } from "@/lib/i18n-helpers";
import { PERMISSION_GROUPS, PRESETS } from "@/lib/permissions";

interface Member {
  id: number; name: string; email: string; phone: string | null; status: string;
  permissions: string[]; last_login_at: string | null;
}

const EMPTY = { name: "", email: "", phone: "", password: "" };
const key = (p: string) => p.replace(".", "_");

/** The owner's screen for creating supervisor accounts and choosing what each one may do. */
export default function AdminTeamPage() {
  const t = useTranslations("team");
  const tu = useTranslations("ui");
  const locale = useLocale();

  const [members, setMembers] = useState<Member[]>([]);
  const [loading, setLoading] = useState(true);
  const [version, setVersion] = useState(0);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const [editing, setEditing] = useState<Member | "new" | null>(null);
  const [form, setForm] = useState(EMPTY);
  const [chosen, setChosen] = useState<string[]>([]);
  const [showPassword, setShowPassword] = useState(false);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState("");
  const [removing, setRemoving] = useState<number | null>(null);

  useEffect(() => {
    let alive = true;
    api.get("/admin/team")
      .then(({ data }) => { if (alive) { setMembers(data.members); setError(""); } })
      .catch((e) => { if (alive) setError(apiErrorMessage(e, tu("failedLoad"))); })
      .finally(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, [version, tu]);

  const open = (member: Member | "new") => {
    setEditing(member);
    setFormError("");
    setShowPassword(false);
    setForm(member === "new" ? EMPTY : { name: member.name, email: member.email, phone: member.phone ?? "", password: "" });
    setChosen(member === "new" ? PRESETS.supervisor : member.permissions);
  };

  /** Ticking an action also ticks "see"; unticking "see" removes the actions of that area. */
  const toggle = (permission: string) => {
    const [area, action] = permission.split(".");
    const view = `${area}.view`;
    setChosen((now) => {
      if (now.includes(permission)) {
        return now.filter((p) => p !== permission && !(action === "view" && p.startsWith(`${area}.`)));
      }
      const hasView = PERMISSION_GROUPS.some((g) => g.permissions.includes(view));
      return Array.from(new Set([...now, permission, ...(hasView ? [view] : [])]));
    });
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (chosen.length === 0) { setFormError(t("chooseOne")); return; }
    setSaving(true); setFormError("");
    try {
      if (editing === "new") {
        await api.post("/admin/team", { ...form, locale, permissions: chosen });
        setNotice(t("created", { email: form.email }));
      } else if (editing) {
        await api.put(`/admin/team/${editing.id}`, { name: form.name, phone: form.phone, password: form.password || undefined, permissions: chosen });
        setNotice(t("saved"));
      }
      setEditing(null);
      setVersion((v) => v + 1);
    } catch (err) {
      setFormError(apiErrorMessage(err, t("failed")));
    }
    setSaving(false);
  };

  const act = async (action: () => Promise<unknown>, done: string) => {
    setError(""); setNotice("");
    try {
      await action();
      setNotice(done);
      setRemoving(null);
      setVersion((v) => v + 1);
    } catch (e) {
      setError(apiErrorMessage(e, t("failed")));
    }
  };

  const field = "w-full border border-stone/30 rounded-md px-3 py-2 text-sm outline-none focus:border-gold-deep";

  return (
    <div className="max-w-4xl">
      <PageHeader title={t("title")} description={t("description")} action={<Button onClick={() => open("new")}>{t("add")}</Button>} />

      <div className="space-y-4">
        {error && <Alert type="error">{error}</Alert>}
        {notice && <Alert type="success">{notice}</Alert>}

        {loading ? (
          <div className="flex justify-center py-16"><Spinner size="lg" /></div>
        ) : members.length === 0 ? (
          <div className="bg-white border border-dashed border-stone/30 rounded-xl p-10 text-center">
            <p className="font-medium text-ink">{t("emptyTitle")}</p>
            <p className="text-sm text-stone mt-1">{t("emptyText")}</p>
          </div>
        ) : (
          <ul className="space-y-3">
            {members.map((m) => (
              <li key={m.id} className="bg-white border border-stone/20 rounded-xl p-4 sm:p-5">
                <div className="flex flex-wrap items-start gap-3">
                  <div className="w-10 h-10 rounded-full bg-gold/15 text-gold-deep flex items-center justify-center font-semibold shrink-0">
                    {m.name.charAt(0).toUpperCase()}
                  </div>
                  <div className="flex-1 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <p className="font-semibold text-ink">{m.name}</p>
                      <Badge variant={m.status === "active" ? "success" : "warning"}>{m.status === "active" ? t("active") : t("paused")}</Badge>
                    </div>
                    <p className="text-sm text-stone break-all">{m.email}</p>
                    <p className="text-xs text-stone/70 mt-0.5">
                      {m.last_login_at ? t("lastSeen", { date: formatDateTime(m.last_login_at) }) : t("neverSeen")}
                    </p>
                  </div>
                  <div className="flex flex-wrap gap-2 w-full sm:w-auto">
                    <Button size="sm" variant="secondary" onClick={() => open(m)}>{t("edit")}</Button>
                    <Button size="sm" variant="secondary" onClick={() => act(() => api.put(`/admin/team/${m.id}`, { status: m.status === "active" ? "suspended" : "active" }), t("saved"))}>
                      {m.status === "active" ? t("pause") : t("resume")}
                    </Button>
                    <Button size="sm" variant="danger" onClick={() => setRemoving(m.id)}>{t("remove")}</Button>
                  </div>
                </div>

                <div className="flex flex-wrap gap-1.5 mt-3">
                  {m.permissions.map((p) => (
                    <span key={p} className="text-xs bg-sand text-ink/80 rounded-full px-2.5 py-1">{t(`perm_${key(p)}`)}</span>
                  ))}
                </div>

                {removing === m.id && (
                  <div className="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 space-y-2">
                    <p className="text-sm text-red-900">{t("removeSure", { name: m.name })}</p>
                    <div className="flex gap-2">
                      <Button size="sm" variant="danger" onClick={() => act(() => api.delete(`/admin/team/${m.id}`), t("removed"))}>{t("removeYes")}</Button>
                      <Button size="sm" variant="secondary" onClick={() => setRemoving(null)}>{t("cancel")}</Button>
                    </div>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>

      <Modal open={editing !== null} onClose={() => setEditing(null)} title={editing === "new" ? t("add") : t("edit")} maxWidth="max-w-2xl">
        <form onSubmit={save} className="space-y-5">
          <div className="grid sm:grid-cols-2 gap-3">
            <label className="block text-sm text-stone">{t("name")}
              <input className={`${field} mt-1`} required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
            </label>
            <label className="block text-sm text-stone">{t("phone")}
              <input className={`${field} mt-1`} dir="ltr" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
            </label>
            <label className="block text-sm text-stone">{t("email")}
              <input className={`${field} mt-1 disabled:bg-sand disabled:text-stone`} dir="ltr" type="email" required autoComplete="off" disabled={editing !== "new"} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />
            </label>
            <label className="block text-sm text-stone">{editing === "new" ? t("password") : t("newPassword")}
              <span className="flex gap-2 mt-1">
                <input className={field} dir="ltr" type={showPassword ? "text" : "password"} minLength={10} required={editing === "new"} autoComplete="new-password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} />
                <button type="button" onClick={() => setShowPassword((s) => !s)} className="text-xs text-gold-deep shrink-0">{showPassword ? t("hide") : t("show")}</button>
              </span>
              <span className="block text-xs text-stone/70 mt-1">{editing === "new" ? t("passwordHint") : t("passwordKeep")}</span>
            </label>
          </div>

          <div>
            <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
              <p className="font-semibold text-sm text-ink">{t("canDo")}</p>
              <div className="flex flex-wrap gap-1.5">
                {(["supervisor", "viewer"] as const).map((p) => (
                  <button key={p} type="button" onClick={() => setChosen(PRESETS[p])} className="text-xs border border-gold/40 text-gold-deep rounded-full px-3 py-1 hover:bg-gold/10">{t(`preset_${p}`)}</button>
                ))}
                <button type="button" onClick={() => setChosen([])} className="text-xs border border-stone/30 text-stone rounded-full px-3 py-1 hover:bg-sand">{t("clear")}</button>
              </div>
            </div>

            <div className="grid sm:grid-cols-2 gap-3">
              {PERMISSION_GROUPS.map((g) => (
                <fieldset key={g.key} className="border border-stone/15 rounded-lg p-3">
                  <legend className="px-1 text-xs font-semibold text-stone">{t(`group_${g.key}`)}</legend>
                  {g.permissions.map((p) => (
                    <label key={p} className="flex items-center gap-2.5 py-1.5 text-sm text-ink cursor-pointer">
                      <input type="checkbox" className="w-4 h-4 accent-[#c9a227]" checked={chosen.includes(p)} onChange={() => toggle(p)} />
                      {t(`perm_${key(p)}`)}
                    </label>
                  ))}
                </fieldset>
              ))}
            </div>
            <p className="text-xs text-stone mt-2">{t("ownerOnly")}</p>
          </div>

          {formError && <Alert type="error">{formError}</Alert>}
          <div className="flex justify-end gap-2">
            <Button type="button" variant="secondary" onClick={() => setEditing(null)}>{t("cancel")}</Button>
            <Button type="submit" loading={saving}>{editing === "new" ? t("create") : t("save")}</Button>
          </div>
        </form>
      </Modal>
    </div>
  );
}
