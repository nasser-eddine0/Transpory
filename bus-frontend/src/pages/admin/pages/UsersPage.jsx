import { useMemo, useState } from "react";
import toast from "react-hot-toast";
import { HiPencilSquare, HiTrash, HiUserPlus } from "react-icons/hi2";
import { RiWhatsappLine } from "react-icons/ri";
import {
  createAdminUser,
  deleteAdminUser,
  disableAdminUser,
  generateAdminUserInviteLink,
  updateAdminUser,
  bulkDeleteAdminUsers,
} from "../../../api/admin";
import ActionButton from "../../../components/ui/ActionButton";
import PanelCard from "../../../components/ui/PanelCard";
import SectionHeader from "../../../components/ui/SectionHeader";
import { useLanguage } from "../../../i18n";
import { emptyUserForm } from "../constants";
import { matchesSmartSearch } from "../utils";
import AdminUserForm from "../components/AdminUserForm";
import ModalShell from "../components/ModalShell";

function UsersPage({ drivers, parents, buses, onRefresh, setBootstrap }) {
  const { t } = useLanguage();
  const [activeRole, setActiveRole] = useState("driver");
  const [search, setSearch] = useState("");
  const [editingUser, setEditingUser] = useState(null);
  const [creating, setCreating] = useState(false);
  const [form, setForm] = useState(emptyUserForm);
  const [isSaving, setIsSaving] = useState(false);
  const [selectedIds, setSelectedIds] = useState([]);

  const roleItems = useMemo(() => ({
    driver: drivers,
    parent: parents,
  }), [drivers, parents]);

  const currentItems = roleItems[activeRole].filter((item) =>
    matchesSmartSearch(search, [item.name, item.email, item.phone, item.cin, item.status])
  );

  const openCreate = () => {
    setEditingUser(null);
    setForm(emptyUserForm);
    setCreating(true);
  };

  const openEdit = (user) => {
    setEditingUser(user);
    setForm({
      name: user.name || "",
      email: user.email || "",
      phone: user.phone || "",
      password: "",
      status: user.status || "active",
      cin: user.cin || "",
      licenseExpiresAt: user.licenseExpiresAt || "",
      busId: user.busId || "",
    });
  };

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    try {
      if (editingUser) {
        await updateAdminUser(editingUser.id, {
          role: activeRole,
          name: form.name.trim(),
          email: form.email.trim(),
          phone: form.phone.trim(),
          password: form.password.trim() || undefined,
          status: form.status,
          cin: form.cin.trim(),
          licenseExpiresAt: activeRole === "driver" ? (form.licenseExpiresAt || null) : null,
          busId: form.busId ? Number(form.busId) : null,
        });
        toast.success(t("accountUpdated"));
      } else {
        await createAdminUser({
          role: activeRole,
          name: form.name.trim(),
          email: form.email.trim(),
          phone: form.phone.trim(),
          cin: form.cin.trim(),
          licenseExpiresAt: activeRole === "driver" ? (form.licenseExpiresAt || null) : null,
          busId: form.busId ? Number(form.busId) : null,
        });
        toast.success(t("accountCreatedMsg"));
      }

      setCreating(false);
      setEditingUser(null);
      setForm(emptyUserForm);
      void onRefresh();
    } catch (error) {
      toast.error(error?.response?.data?.message || t("saveError"));
    } finally {
      setIsSaving(false);
    }
  };

  const handleDisable = async (userId) => {
    // Optimistic Update: Update status locally first
    setBootstrap((prev) => ({
      ...prev,
      users: {
        ...prev.users,
        [userId]: { ...prev.users[userId], status: "disabled" }
      },
      // Also update in specialized collections if needed
      drivers: prev.drivers[userId] ? { ...prev.drivers[userId], status: "disabled" } : prev.drivers,
      parents: prev.parents[userId] ? { ...prev.parents[userId], status: "disabled" } : prev.parents,
    }));

    try {
      await disableAdminUser(userId);
      toast.success(t("accountDisabled"));
      setEditingUser(null);
      void onRefresh();
    } catch (error) {
      toast.error(error?.response?.data?.message || t("saveError"));
      void onRefresh(); // Rollback by refreshing from server
    }
  };

  const handleDelete = async (userId) => {
    if (!window.confirm(t("deleteConfirm"))) return;

    setBootstrap((prev) => {
      const newUsers = { ...prev.users };
      delete newUsers[userId];
      const newDrivers = { ...prev.drivers };
      delete newDrivers[userId];
      const newParents = { ...prev.parents };
      delete newParents[userId];
      return { ...prev, users: newUsers, drivers: newDrivers, parents: newParents };
    });

    try {
      await deleteAdminUser(userId);
      toast.success(t("accountDeleted"));
      setEditingUser(null);
      setSelectedIds([]);
      void onRefresh();
    } catch (error) {
      toast.error(error?.response?.data?.message || t("saveError"));
      void onRefresh();
    }
  };

  const handleBulkDelete = async () => {
    if (selectedIds.length === 0) return;
    if (!window.confirm(`${t("deleteConfirm")} (${selectedIds.length})`)) return;

    try {
      await bulkDeleteAdminUsers(selectedIds);
      toast.success(`${selectedIds.length} ${t("accountDeleted")}`);
      setSelectedIds([]);
      void onRefresh();
    } catch (error) {
      toast.error(error?.response?.data?.message || t("saveError"));
    }
  };

  const toggleSelect = (id) => {
    setSelectedIds((prev) =>
      prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id]
    );
  };

  const toggleSelectAll = () => {
    if (selectedIds.length === currentItems.length) {
      setSelectedIds([]);
    } else {
      setSelectedIds(currentItems.map((u) => u.id));
    }
  };

  const handleSendWhatsApp = async (user) => {
    const phone = user.phone?.replace(/[^0-9]/g, "");
    if (!phone) {
      toast.error(t("noPhoneError"));
      return;
    }

    try {
      const { data } = await generateAdminUserInviteLink(user.id);
      const activationUrl = `${window.location.origin}/activate?token=${encodeURIComponent(data.token)}&email=${encodeURIComponent(data.email)}`;
      const message = t("whatsappInviteMessage", {
        name: user.name,
        email: data.email,
        url: activationUrl,
      });

      const whatsappUrl = `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
      window.open(whatsappUrl, "_blank");
    } catch (error) {
      toast.error(error?.response?.data?.message || t("saveError"));
    }
  };

  const handleBulkSendWhatsApp = async () => {
    const selectedUsers = currentItems.filter((u) => selectedIds.includes(u.id) && u.phone?.replace(/[^0-9]/g, ""));
    if (!selectedUsers.length) {
      toast.error(t("noPhoneError"));
      return;
    }

    toast.success(t("sendingWhatsApp", { count: selectedUsers.length }));

    for (let index = 0; index < selectedUsers.length; index += 1) {
      const user = selectedUsers[index];
      const phone = user.phone.replace(/[^0-9]/g, "");

      try {
        const { data } = await generateAdminUserInviteLink(user.id);
        const activationUrl = `${window.location.origin}/activate?token=${encodeURIComponent(data.token)}&email=${encodeURIComponent(data.email)}`;
        const message = t("whatsappInviteMessage", {
          name: user.name,
          email: data.email,
          url: activationUrl,
        });
        const whatsappUrl = `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;

        setTimeout(() => {
          window.open(whatsappUrl, "_blank");
        }, index * 500);
      } catch (error) {
        toast.error(error?.response?.data?.message || t("saveError"));
      }
    }
  };

  return (
    <div className="space-y-6">
      <PanelCard className="space-y-5">
        <div className="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
          <SectionHeader eyebrow={t("accounts")} title={`${t("driver")} / ${t("parent")}`} description={t("centralizedSQL")} />
          <div className="flex flex-wrap gap-3">
            <input className="app-input h-10 w-full sm:w-[260px]" placeholder={t("searchPlaceholder")} value={search} onChange={(event) => setSearch(event.target.value)} />
            <ActionButton onClick={openCreate}>
              <HiUserPlus />
              {t("addUser")}
            </ActionButton>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          {["driver", "parent"].map((role) => (
            <button
              key={role}
              type="button"
              onClick={() => { setActiveRole(role); setSelectedIds([]); }}
              className={`rounded-full px-4 py-2 text-sm font-bold ${activeRole === role ? "bg-accent text-slate-950" : "border border-line bg-white text-muted"}`}
            >
              {role === "driver" ? t("driver") : t("parent")}
            </button>
          ))}
          {currentItems.length > 0 && (
            <button
              type="button"
              onClick={toggleSelectAll}
              className="ml-auto rounded-full border border-line bg-white px-3 py-1.5 text-xs font-bold text-muted transition hover:border-accent hover:text-main"
            >
              {selectedIds.length === currentItems.length ? t("deselectAll") : t("selectAll")}
            </button>
          )}
          {selectedIds.length > 0 && (
            <>
              {activeRole !== 'admin' && currentItems.some((item) => selectedIds.includes(item.id) && item.status === 'invited') && (
                <button
                  type="button"
                  onClick={handleBulkSendWhatsApp}
                  className="flex items-center gap-1.5 rounded-full bg-[#25D366]/10 border border-[#25D366]/30 px-3 py-1.5 text-xs font-bold text-[#25D366] transition hover:bg-[#25D366]/20"
                >
                  <RiWhatsappLine className="text-sm" />
                  {t("whatsapp")} ({selectedIds.length})
                </button>
              )}
              <button
                type="button"
                onClick={handleBulkDelete}
                className="flex items-center gap-1.5 rounded-full bg-red-500/10 px-3 py-1.5 text-xs font-bold text-red-500 transition hover:bg-red-500/20"
              >
                <HiTrash className="text-sm" />
                {t("delete")} ({selectedIds.length})
              </button>
            </>
          )}
        </div>

        <div className="space-y-3">
          {currentItems.map((user) => (
            <div key={user.id} className={`flex flex-col gap-4 rounded-[24px] border p-4 lg:flex-row lg:items-center lg:justify-between transition ${selectedIds.includes(user.id) ? "border-accent bg-accent/5" : "border-line bg-card-soft"}`}>
              <div className="flex items-center gap-3">
                <input
                  type="checkbox"
                  checked={selectedIds.includes(user.id)}
                  onChange={() => toggleSelect(user.id)}
                  className="h-4 w-4 rounded border-gray-300 accent-[#71d9cd]"
                />
                <div>
                  <div className="flex flex-wrap items-center gap-2">
                    <h4 className="text-lg font-bold text-main">{user.name}</h4>
                    <span className="rounded-full bg-white px-3 py-1 text-xs font-bold text-muted">{user.status}</span>
                  </div>
                  <p className="mt-1 text-sm text-muted">
                    {user.email} - {user.phone || t("phone")}
                    {user.cin ? ` - ${user.cin}` : ""}
                    {user.licenseExpiresAt && new Date(user.licenseExpiresAt).getTime() < Date.now()
                      ? " • ⚠️ Permis expiré"
                      : ""}
                  </p>
                </div>
              </div>
              <div className="flex gap-3">
                {activeRole !== 'admin' && user.status === 'invited' && (
                  <ActionButton 
                    onClick={() => handleSendWhatsApp(user)} 
                    className="bg-[#25D366]/10 border border-[#25D366]/30 text-[#25D366] hover:bg-[#25D366]/20"
                  >
                    <RiWhatsappLine className="text-lg" />
                    {t("whatsapp")}
                  </ActionButton>
                )}
                <ActionButton variant="soft" onClick={() => openEdit(user)}>
                  <HiPencilSquare />
                  {t("edit")}
                </ActionButton>
                <ActionButton variant="danger" onClick={() => handleDelete(user.id)}>
                  <HiTrash />
                  {t("delete")}
                </ActionButton>
              </div>
            </div>
          ))}
        </div>
      </PanelCard>

      {creating || editingUser ? (
        <ModalShell
          title={editingUser ? `${t("edit")} ${editingUser.name}` : `${t("createAccount")} ${activeRole === "driver" ? t("driver") : t("parent")}`}
          description={t("centralizedSQL")}
          onClose={() => {
            setCreating(false);
            setEditingUser(null);
          }}
        >
          <AdminUserForm
            role={activeRole}
            form={form}
            setForm={setForm}
            onSubmit={handleSubmit}
            submitLabel={editingUser ? t("save") : t("createBtn")}
            isSaving={isSaving}
            busOptions={buses}
          />
          {editingUser ? (
            <div className="mt-4 flex justify-end">
              <ActionButton variant="danger" onClick={() => handleDisable(editingUser.id)} disabled={isSaving}>
                {t("disableAccount")}
              </ActionButton>
            </div>
          ) : null}
        </ModalShell>
      ) : null}
    </div>
  );
}

export default UsersPage;
