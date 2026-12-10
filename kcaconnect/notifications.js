(function () {
  function getActiveUser() {
    try {
      const raw =
        sessionStorage.getItem("kca_user") || localStorage.getItem("kca_user");
      return raw ? JSON.parse(raw) : null;
    } catch (e) {
      return null;
    }
  }

  function getReadKey(staffId) {
    return `kca_read_notifs_${staffId}`;
  }

  function getReadIds(staffId) {
    try {
      return JSON.parse(localStorage.getItem(getReadKey(staffId)) || "[]");
    } catch (e) {
      return [];
    }
  }

  function markAsRead(staffId, ids) {
    const existing = new Set(getReadIds(staffId));
    ids.forEach((id) => existing.add(id));
    // Keep storage tidy (last 100 read IDs)
    const trimmed = Array.from(existing).slice(-100);
    localStorage.setItem(getReadKey(staffId), JSON.stringify(trimmed));
  }

  function injectBellUI() {
    if (document.getElementById("kcaNotifDropdownWrap")) return true;

    const logoutBtn =
      document.querySelector('button[onclick="logoutAdmin()"]') ||
      document.querySelector('button[onclick="logoutStaff()"]');
    if (!logoutBtn || !logoutBtn.parentElement) return false;

    const wrapper = document.createElement("div");
    wrapper.id = "kcaNotifDropdownWrap";
    wrapper.className = "dropdown d-inline-block";
    wrapper.innerHTML = `
      <button
        type="button"
        id="kcaNotifBellBtn"
        class="btn p-0 border-0 position-relative"
        data-bs-toggle="dropdown"
        data-bs-auto-close="outside"
        aria-expanded="false"
        title="Notifications"
      >
        <div
          class="rounded-circle d-flex align-items-center justify-content-center shadow-sm border"
          style="width: 38px; height: 38px; background-color: #f8fafc; color: #0563c1;"
        >
          <i class="bi bi-bell-fill fs-5"></i>
        </div>
        <span
          id="kcaNotifBadge"
          class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none"
          style="font-size: 0.65rem; min-width: 18px;"
        >0</span>
      </button>
      <div
        class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 p-0 mt-2"
        style="width: 320px; max-width: 90vw; overflow: hidden; z-index: 1080;"
      >
        <div class="d-flex justify-content-between align-items-center px-3 py-2 bg-light border-bottom">
          <span class="fw-bold small text-dark"><i class="bi bi-bell me-1 text-primary"></i>Notifications</span>
          <button type="button" id="kcaMarkAllReadBtn" class="btn btn-link btn-sm p-0 text-decoration-none small fw-semibold">
            Mark all read
          </button>
        </div>
        <div id="kcaNotifList" style="max-height: 340px; overflow-y: auto;">
          <div class="text-center text-muted small py-4">Loading notifications...</div>
        </div>
      </div>
    `;

    logoutBtn.parentElement.insertBefore(wrapper, logoutBtn);
    return true;
  }

  let latestNotifs = [];

  function renderNotifications(staffId) {
    const badgeEl = document.getElementById("kcaNotifBadge");
    const listEl = document.getElementById("kcaNotifList");
    if (!badgeEl || !listEl) return;

    const readIds = new Set(getReadIds(staffId));
    const unreadCount = latestNotifs.filter((n) => !readIds.has(n.id)).length;

    if (unreadCount > 0) {
      badgeEl.innerText = unreadCount > 99 ? "99+" : unreadCount;
      badgeEl.classList.remove("d-none");
    } else {
      badgeEl.classList.add("d-none");
    }

    if (latestNotifs.length === 0) {
      listEl.innerHTML = `<div class="text-center text-muted small py-4"><i class="bi bi-check2-all fs-4 d-block mb-1 text-success"></i>You're all caught up!</div>`;
      return;
    }

    listEl.innerHTML = "";
    latestNotifs.forEach((n) => {
      const isUnread = !readIds.has(n.id);
      const item = document.createElement("a");
      item.href = n.link || "#";
      item.className = `d-flex align-items-start gap-2 px-3 py-2 border-bottom text-decoration-none ${
        isUnread ? "bg-primary-subtle bg-opacity-25" : "bg-white"
      }`;
      item.innerHTML = `
        <i class="bi ${n.icon || "bi-info-circle text-primary"} fs-5 mt-1"></i>
        <div class="flex-grow-1" style="min-width: 0;">
          <div class="d-flex justify-content-between align-items-center gap-1">
            <strong class="text-dark small text-truncate">${n.title}</strong>
            ${isUnread ? '<span class="badge bg-danger rounded-circle p-1" style="width:7px;height:7px;"></span>' : ""}
          </div>
          <div class="text-secondary" style="font-size: 0.78rem; line-height: 1.35;">${n.message}</div>
          <div class="text-muted mt-1" style="font-size: 0.7rem;">${n.time || ""}</div>
        </div>
      `;
      item.addEventListener("click", () => {
        markAsRead(staffId, [n.id]);
      });
      listEl.appendChild(item);
    });
  }

  function fetchNotifications() {
    const user = getActiveUser();
    if (!user) return;
    const staffId = user.id || user.staff_id || "";
    if (!staffId) return;

    fetch(
      `../php/notifications.php?staff_id=${encodeURIComponent(staffId)}&_t=${Date.now()}`,
    )
      .then((res) => res.json())
      .then((data) => {
        if (data.success && Array.isArray(data.notifications)) {
          latestNotifs = data.notifications;
          renderNotifications(staffId);
        }
      })
      .catch(() => {});
  }

  window.addEventListener("DOMContentLoaded", () => {
    const user = getActiveUser();
    if (!user) return;
    const staffId = user.id || user.staff_id || "";
    if (!injectBellUI()) return;

    const markBtn = document.getElementById("kcaMarkAllReadBtn");
    if (markBtn) {
      markBtn.addEventListener("click", () => {
        markAsRead(
          staffId,
          latestNotifs.map((n) => n.id),
        );
        renderNotifications(staffId);
      });
    }

    fetchNotifications();
    setInterval(fetchNotifications, 60000); // Auto-refresh every 60 seconds
  });
})();
