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

  function getAuthHeaders() {
    const token = sessionStorage.getItem("kca_token");
    return token ? { Authorization: `Bearer ${token}` } : {};
  }

  function postNotifState(staffId, action, ids) {
    if (!staffId || !ids || ids.length === 0) return;
    const formData = new FormData();
    formData.append("staff_id", staffId);
    formData.append("action", action);
    formData.append("ids", JSON.stringify(ids));

    fetch("../php/notifications.php", {
      method: "POST",
      headers: getAuthHeaders(),
      body: formData,
      keepalive: true,
    }).catch(() => {});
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
        style="width: 330px; max-width: 90vw; overflow: hidden; z-index: 1080;"
      >
        <div class="d-flex justify-content-between align-items-center px-3 py-2 bg-light border-bottom gap-2">
          <span class="fw-bold small text-dark text-nowrap"><i class="bi bi-bell me-1 text-primary"></i>Notifications</span>
          <div class="d-flex align-items-center gap-2 text-nowrap">
            <button type="button" id="kcaMarkAllReadBtn" class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold" style="font-size: 0.76rem;">
              Mark all read
            </button>
            <span class="text-muted" style="font-size: 0.75rem;">|</span>
            <button type="button" id="kcaClearAllBtn" class="btn btn-link btn-sm p-0 text-decoration-none text-danger fw-semibold" style="font-size: 0.76rem;">
              Clear all
            </button>
          </div>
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

    const unreadCount = latestNotifs.filter((n) => !n.is_read).length;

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
      const isUnread = !n.is_read;
      const row = document.createElement("div");
      row.className = `d-flex align-items-start border-bottom ${
        isUnread ? "bg-primary-subtle bg-opacity-25" : "bg-white"
      }`;

      const link = document.createElement("a");
      link.href = n.link || "#";
      link.className =
        "d-flex align-items-start gap-2 ps-3 pe-1 py-2 text-decoration-none flex-grow-1";
      link.style.minWidth = "0";
      link.innerHTML = `
        <i class="bi ${n.icon || "bi-info-circle text-primary"} fs-5 mt-1"></i>
        <div class="flex-grow-1" style="min-width: 0;">
          <div class="d-flex align-items-center gap-1">
            <strong class="text-dark small text-truncate">${n.title}</strong>
            ${isUnread ? '<span class="badge bg-danger rounded-circle p-1 flex-shrink-0" style="width:7px;height:7px;"></span>' : ""}
          </div>
          <div class="text-secondary" style="font-size: 0.78rem; line-height: 1.35;">${n.message}</div>
          <div class="text-muted mt-1" style="font-size: 0.7rem;">${n.time || ""}</div>
        </div>
      `;
      link.addEventListener("click", () => {
        if (!n.is_read) {
          n.is_read = true;
          postNotifState(staffId, "mark_read", [n.id]);
        }
      });

      const dismissBtn = document.createElement("button");
      dismissBtn.type = "button";
      dismissBtn.className =
        "btn btn-sm border-0 text-muted px-2 py-2 flex-shrink-0 shadow-none";
      dismissBtn.title = "Dismiss";
      dismissBtn.setAttribute("aria-label", "Dismiss notification");
      dismissBtn.innerHTML =
        '<i class="bi bi-x-lg" style="font-size: 0.72rem;"></i>';
      dismissBtn.addEventListener("click", (e) => {
        e.preventDefault();
        e.stopPropagation();
        latestNotifs = latestNotifs.filter((item) => item.id !== n.id);
        renderNotifications(staffId);
        postNotifState(staffId, "dismiss", [n.id]);
      });

      row.appendChild(link);
      row.appendChild(dismissBtn);
      listEl.appendChild(row);
    });
  }

  function fetchNotifications() {
    const user = getActiveUser();
    if (!user) return;
    const staffId = user.id || user.staff_id || "";
    if (!staffId) return;

    fetch(
      `../php/notifications.php?staff_id=${encodeURIComponent(staffId)}&_t=${Date.now()}`,
      { headers: getAuthHeaders() },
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
        const unreadIds = latestNotifs
          .filter((n) => !n.is_read)
          .map((n) => n.id);
        latestNotifs.forEach((n) => (n.is_read = true));
        renderNotifications(staffId);
        postNotifState(staffId, "mark_read", unreadIds);
      });
    }

    const clearBtn = document.getElementById("kcaClearAllBtn");
    if (clearBtn) {
      clearBtn.addEventListener("click", () => {
        const idsToDismiss = latestNotifs.map((n) => n.id);
        latestNotifs = [];
        renderNotifications(staffId);
        postNotifState(staffId, "dismiss", idsToDismiss);
      });
    }

    fetchNotifications();
    setInterval(fetchNotifications, 60000); // Auto-refresh every 60 seconds
  });
})();
