/* ===================== STATE & HELPERS ===================== */
let STATE = { settings: {}, tables: [], products: [], customers: [] };
let currentTableId = null;

/* ===================== AUTH & LICENSE ===================== */
async function fetchAuthState() {
  const res = await fetch('api.php?action=auth_state');
  return res.json();
}
async function guardAuth() {
  const state = await fetchAuthState();
  if (state.needs_setup || !state.logged_in || !state.license || state.license.state !== 'active') {
    location.href = 'login.html';
    return null;
  }
  updateLicenseBanner(state.license);
  return state;
}
function updateLicenseBanner(license) {
  const el = document.getElementById('licenseBanner');
  if (!el) return;
  if (license.days_left !== null && license.days_left <= 7) {
    el.style.display = 'inline-block';
    el.textContent = license.days_left <= 0 ? '⚠️ Bản quyền hết hạn hôm nay' : `⚠️ Bản quyền còn ${license.days_left} ngày`;
  } else {
    el.style.display = 'none';
  }
}
document.getElementById('licenseBanner').addEventListener('click', () => switchView('settings'));
document.getElementById('navLogout').addEventListener('click', async () => {
  try { await api('auth_logout'); } catch (e) {}
  location.href = 'login.html';
});
/* ===================== THEME ===================== */
const THEME_KEY = 'bidacafe_theme';
function applyTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  document.getElementById('themeToggle').textContent = theme === 'light' ? '🌙' : '☀️';
  document.getElementById('themeToggle').title = theme === 'light' ? 'Chuyển sang giao diện tối' : 'Chuyển sang giao diện sáng';
  localStorage.setItem(THEME_KEY, theme);
}
document.getElementById('themeToggle').addEventListener('click', () => {
  const cur = document.documentElement.getAttribute('data-theme') || 'light';
  applyTheme(cur === 'light' ? 'dark' : 'light');
});
applyTheme(localStorage.getItem(THEME_KEY) || 'light');

/* ===================== PWA: INSTALL & SERVICE WORKER ===================== */
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('sw.js').catch(() => {});
  });
}
let deferredInstallPrompt = null;
const installBtn = document.getElementById('installBtn');
window.addEventListener('beforeinstallprompt', (e) => {
  e.preventDefault();
  deferredInstallPrompt = e;
  if (installBtn) installBtn.style.display = 'inline-flex';
});
if (installBtn) {
  installBtn.addEventListener('click', async () => {
    if (!deferredInstallPrompt) return;
    installBtn.style.display = 'none';
    deferredInstallPrompt.prompt();
    await deferredInstallPrompt.userChoice;
    deferredInstallPrompt = null;
  });
}
window.addEventListener('appinstalled', () => {
  if (installBtn) installBtn.style.display = 'none';
  deferredInstallPrompt = null;
});

function fmt(n) {
  n = Math.round(Number(n) || 0);
  return n.toLocaleString('vi-VN') + 'đ';
}
function fmtNum(n) { return Number(n || 0).toLocaleString('vi-VN'); }
// Escape chuỗi do người dùng nhập (tên khách, tên sản phẩm, ghi chú...) trước khi chèn vào innerHTML,
// tránh HTML/script lạ chèn vào tên bị thực thi khi hiển thị (XSS lưu trữ).
const ESC_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
function esc(str) { return String(str ?? '').replace(/[&<>"']/g, c => ESC_MAP[c]); }

async function api(action, { method = 'GET', body = null, params = {} } = {}) {
  let url = 'api.php?action=' + encodeURIComponent(action);
  for (const k in params) url += '&' + k + '=' + encodeURIComponent(params[k]);
  const opts = { method };
  if (body) {
    opts.method = 'POST';
    opts.headers = { 'Content-Type': 'application/json' };
    opts.body = JSON.stringify(body);
  }
  const res = await fetch(url, opts);
  const data = await res.json();
  if (!res.ok || data.ok === false) {
    toast(data.error || 'Có lỗi xảy ra', 'err');
    throw new Error(data.error || 'API error');
  }
  return data;
}

function toast(msg, type = 'ok') {
  const wrap = document.getElementById('toastWrap');
  const el = document.createElement('div');
  el.className = 'toast ' + type;
  el.textContent = msg;
  wrap.appendChild(el);
  setTimeout(() => el.remove(), 3200);
}

let topModalZ = 100;
function openModal(id) {
  const el = document.getElementById(id);
  el.style.zIndex = String(++topModalZ);
  el.classList.add('show');
}
function closeModal(id) { document.getElementById(id).classList.remove('show'); }

document.querySelectorAll('[data-close]').forEach(btn => {
  btn.addEventListener('click', () => closeModal(btn.dataset.close));
});
document.querySelectorAll('.overlay').forEach(ov => {
  ov.addEventListener('click', e => { if (e.target === ov) ov.classList.remove('show'); });
});
// huỷ yêu cầu "chọn khách vừa tạo" nếu đóng modal khách hàng mà không lưu
document.getElementById('modalCustomer').addEventListener('click', e => {
  if (e.target.closest('[data-close]') || e.target === document.getElementById('modalCustomer')) {
    pendingPicker = null;
  }
});

/* ===================== NAV ===================== */
const titles = {
  tables: 'Bàn chơi', products: 'Kho & Sản phẩm', customers: 'Khách hàng', debts: 'Công nợ',
  reports: 'Báo cáo & Thống kê', settings: 'Cài đặt'
};
function switchView(view) {
  document.querySelectorAll('.nav-item').forEach(n => n.classList.toggle('active', n.dataset.view === view));
  document.querySelectorAll('.view').forEach(v => v.classList.toggle('active', v.id === 'view-' + view));
  document.getElementById('viewTitle').textContent = titles[view];
  if (view === 'products') renderProducts();
  if (view === 'customers') renderCustomers();
  if (view === 'debts') renderDebts();
  if (view === 'settings') renderSettings();
  if (view === 'reports') { setDefaultReportDates(); runReport(); }
}
document.querySelectorAll('.nav-item').forEach(n => n.addEventListener('click', () => switchView(n.dataset.view)));
window.switchView = switchView;
document.getElementById('btnManageTables').addEventListener('click', () => openModal('modalManageTables'));

/* ===================== CLOCK ===================== */
setInterval(() => {
  document.getElementById('clock').textContent = new Date().toLocaleTimeString('vi-VN');
}, 1000);

/* ===================== LOAD STATE ===================== */
async function loadState() {
  const data = await api('get_state');
  STATE.settings = data.settings;
  STATE.tables = data.tables;
  STATE.products = data.products;
  STATE.customers = data.customers;
  document.getElementById('brandName').textContent = STATE.settings.shop_name || 'BIDA CLUB';
  renderTables();
}

/* ===================== TABLES VIEW ===================== */
function elapsedStr(startIso) {
  const ms = Date.now() - new Date(startIso).getTime();
  const s = Math.max(0, Math.floor(ms / 1000));
  const h = String(Math.floor(s / 3600)).padStart(2, '0');
  const m = String(Math.floor((s % 3600) / 60)).padStart(2, '0');
  const sec = String(s % 60).padStart(2, '0');
  return `${h}:${m}:${sec}`;
}
function minutesSince(startIso) {
  return Math.max(0, (Date.now() - new Date(startIso).getTime()) / 60000);
}
function roundTo(val, step) {
  step = step || 500;
  return Math.round(val / step) * step;
}
function timeCostFor(table) {
  if (table.status !== 'dang_choi' || !table.session_start) return 0;
  const mins = minutesSince(table.session_start);
  return roundTo((mins / 60) * Number(table.hourly_rate || 0), Number(STATE.settings.round_to || 500));
}
function itemsCostFor(table) {
  return (table.items || []).reduce((s, it) => s + it.price * it.qty, 0);
}

function renderTables() {
  const grid = document.getElementById('tablesGrid');
  grid.innerHTML = '';
  STATE.tables.forEach(t => {
    const busy = t.status === 'dang_choi';
    const billByTime = Number(t.hourly_rate || 0) > 0;
    const card = document.createElement('div');
    card.className = 'table-card type-' + t.type + ' ' + (busy ? 'busy' : 'free');
    card.dataset.id = t.id;
    card.innerHTML = `
      <div class="tc-top">
        <div class="tc-icon" style="${t.color ? `background:${esc(t.color)}33;` : ''}">${esc(t.icon) || (t.type === 'bida' ? '🎱' : '☕')}</div>
        <div class="tc-head">
          <div class="tc-name">${t.color ? `<span class="tc-dot" style="background:${esc(t.color)};"></span>` : ''}${esc(t.name)}</div>
        </div>
        <span class="badge ${busy ? 'busy' : 'free'}">${busy ? (billByTime ? 'ĐANG CHƠI' : 'CÓ KHÁCH') : 'TRỐNG'}</span>
      </div>
      ${busy ? `
        <div class="tc-stats">
          ${billByTime ? `<span class="tc-timer" data-timer="${t.id}">${elapsedStr(t.session_start)}</span>` : ''}
          <span class="tc-cost" data-cost="${t.id}">${fmt(timeCostFor(t) + itemsCostFor(t))}</span>
        </div>
        <div class="tc-customer">👤 ${esc(t.customer_name) || 'Khách lẻ'} · ${(t.items || []).length} món${t.bet_note ? ` · 🎯 ${esc(t.bet_note)}` : ''}</div>
      ` : `
        <div class="tc-rate">${t.hourly_rate > 0 ? fmt(t.hourly_rate) + ' / giờ' : 'Không tính giờ'}</div>
      `}
    `;
    card.addEventListener('click', () => openTableModal(t.id));
    grid.appendChild(card);
  });
}

// live refresh timers without full re-render
setInterval(() => {
  STATE.tables.filter(t => t.status === 'dang_choi').forEach(t => {
    const tEl = document.querySelector(`[data-timer="${t.id}"]`);
    const cEl = document.querySelector(`[data-cost="${t.id}"]`);
    if (tEl) tEl.textContent = elapsedStr(t.session_start);
    if (cEl) cEl.textContent = fmt(timeCostFor(t) + itemsCostFor(t));
  });
  if (currentTableId) refreshModalTimer();
}, 1000);

/* ===================== CUSTOMER AUTOCOMPLETE PICKER ===================== */
let pendingPicker = null; // picker waiting for a newly-created customer

function setupCustomerPicker({ inputId, hiddenId, listId, addBtnId, onSelect }) {
  const input = document.getElementById(inputId);
  const hidden = document.getElementById(hiddenId);
  const list = document.getElementById(listId);
  const addBtn = document.getElementById(addBtnId);

  function renderList() {
    const q = input.value.trim().toLowerCase();
    let matches = STATE.customers;
    if (q) {
      matches = matches.filter(c =>
        c.name.toLowerCase().includes(q) ||
        (c.phone || '').includes(q) ||
        (c.card_code || '').toLowerCase().includes(q)
      );
    }
    matches = matches.slice(0, 8);
    if (!matches.length) {
      list.innerHTML = `<div class="cust-empty-row">Không tìm thấy khách hàng — bấm "+ Thêm" để tạo mới</div>`;
    } else {
      list.innerHTML = matches.map(c => `
        <div class="cust-item" data-id="${c.id}">
          <span>${esc(c.name)}</span>
          <span class="ci-sub">${esc(c.phone) || ''}${c.card_code ? ' · ' + esc(c.card_code) : ''}${c.debt > 0 ? ' · Nợ ' + fmt(c.debt) : ''}</span>
        </div>
      `).join('');
    }
    list.classList.add('show');
    list.querySelectorAll('.cust-item').forEach(el => {
      el.addEventListener('mousedown', (e) => {
        e.preventDefault();
        const c = STATE.customers.find(x => x.id === el.dataset.id);
        picker.select(c);
      });
    });
  }

  input.addEventListener('focus', renderList);
  input.addEventListener('input', () => { hidden.value = ''; renderList(); });
  input.addEventListener('blur', () => setTimeout(() => list.classList.remove('show'), 150));
  addBtn.addEventListener('click', () => {
    pendingPicker = picker;
    openCustomerModal(null, input.value.trim());
  });

  const picker = {
    select(c) {
      if (c) { hidden.value = c.id; input.value = c.name; }
      else { hidden.value = ''; input.value = ''; }
      list.classList.remove('show');
      if (onSelect) onSelect(c ? c.id : '');
    },
    clear() { picker.select(null); },
    highlightRequired(on) {
      input.closest('.cust-picker').classList.toggle('required', !!on);
    }
  };
  return picker;
}

const freePicker = setupCustomerPicker({
  inputId: 'mtCustomerInput', hiddenId: 'mtCustomerId', listId: 'mtCustomerList', addBtnId: 'btnQuickAddFree'
});
const busyPicker = setupCustomerPicker({
  inputId: 'mtCustomerInputBusy', hiddenId: 'mtCustomerIdBusy', listId: 'mtCustomerListBusy', addBtnId: 'btnQuickAddBusy',
  onSelect: async (id) => {
    const data = await api('table_set_customer', { body: { id: currentTableId, customer_id: id || null } });
    STATE.tables = data.tables;
    updatePaymentMethodValidation();
  }
});

async function openTableModal(id) {
  let t = STATE.tables.find(x => x.id === id);
  if (!t) return;

  // Bàn không tính giờ (vd: bàn cafe chỉ uống nước): mở là vào thẳng màn order, khỏi qua bước "Bắt đầu chơi"
  if (t.status === 'trong' && !(Number(t.hourly_rate || 0) > 0)) {
    const data = await api('table_start', { body: { id, customer_id: null } });
    STATE.tables = data.tables;
    renderTables();
    t = STATE.tables.find(x => x.id === id);
  }

  currentTableId = id;
  document.getElementById('mtTitle').textContent = t.name;
  const busy = t.status === 'dang_choi';
  document.getElementById('mtBodyFree').style.display = busy ? 'none' : 'block';
  document.getElementById('mtBodyBusy').style.display = busy ? 'block' : 'none';
  document.getElementById('modalTableBox').classList.toggle('wide', busy);

  if (!busy) {
    freePicker.clear();
  } else {
    const c = t.customer_id ? STATE.customers.find(x => x.id === t.customer_id) : null;
    busyPicker.select(c || null);
    document.getElementById('mtDiscount').value = 0;
    document.getElementById('mtBetNote').value = t.bet_note || '';
    syncBetChipsActive(t.bet_note || '');
    renderProductPickGrid();
    renderOrderList(t);
    refreshModalTimer();
    updatePaymentMethodValidation();
  }
  openModal('modalTable');
}

function updatePaymentMethodValidation() {
  const isDebt = document.getElementById('mtPaymentMethod').value === 'debt';
  const hasCustomer = !!document.getElementById('mtCustomerIdBusy').value;
  busyPicker.highlightRequired(isDebt && !hasCustomer);
}
document.getElementById('mtPaymentMethod').addEventListener('change', updatePaymentMethodValidation);

function refreshModalTimer() {
  const t = STATE.tables.find(x => x.id === currentTableId);
  if (!t || t.status !== 'dang_choi') return;
  const billByTime = Number(t.hourly_rate || 0) > 0;
  const timerEl = document.getElementById('mtTimer');
  timerEl.style.display = billByTime ? '' : 'none';
  if (billByTime) timerEl.textContent = elapsedStr(t.session_start);
  const tc = timeCostFor(t);
  document.getElementById('mtTimeCost').textContent = billByTime ? ('Tiền giờ: ' + fmt(tc)) : '☕ Không tính giờ';
  updateTotals(t);
}

function renderProductPickGrid() {
  const grid = document.getElementById('mtProductGrid');
  grid.innerHTML = '';
  STATE.products.forEach(p => {
    const div = document.createElement('div');
    div.className = 'product-pick';
    div.innerHTML = `
      <div class="pp-name">${esc(p.name)}</div>
      <div class="pp-price">${fmt(p.price)}</div>
      <div class="pp-stock">Còn ${fmtNum(p.stock)} ${esc(p.unit)}</div>
    `;
    if (p.stock <= 0) { div.style.opacity = .4; div.style.cursor = 'not-allowed'; }
    else div.addEventListener('click', () => addItemToTable(p.id));
    grid.appendChild(div);
  });
}

async function addItemToTable(productId) {
  const data = await api('table_add_item', { body: { table_id: currentTableId, product_id: productId, qty: 1 } });
  STATE.tables = data.tables;
  STATE.products = data.products;
  const t = STATE.tables.find(x => x.id === currentTableId);
  renderOrderList(t);
  renderProductPickGrid();
  updateTotals(t);
}

async function removeItemFromTable(productId) {
  const data = await api('table_remove_item', { body: { table_id: currentTableId, product_id: productId } });
  STATE.tables = data.tables;
  STATE.products = data.products;
  const t = STATE.tables.find(x => x.id === currentTableId);
  renderOrderList(t);
  renderProductPickGrid();
  updateTotals(t);
}

function renderOrderList(t) {
  const wrap = document.getElementById('mtOrderList');
  wrap.innerHTML = '';
  if (!t.items || t.items.length === 0) {
    wrap.innerHTML = '<div class="empty-hint" style="padding:16px;">Chưa có món nào</div>';
    return;
  }
  t.items.forEach(it => {
    const row = document.createElement('div');
    row.className = 'order-row';
    row.innerHTML = `
      <div>
        <div class="oi-name">${esc(it.name)}</div>
        <div class="oi-sub">${fmt(it.price)} × ${it.qty}</div>
      </div>
      <div class="row" style="gap:8px;">
        <div class="oi-price">${fmt(it.price * it.qty)}</div>
        <button class="qty-btn" data-remove="${it.product_id}">✕</button>
      </div>
    `;
    row.querySelector('[data-remove]').addEventListener('click', () => removeItemFromTable(it.product_id));
    wrap.appendChild(row);
  });
}

function updateTotals(t) {
  const timeCost = timeCostFor(t);
  const itemsCost = itemsCostFor(t);
  const discount = Number(document.getElementById('mtDiscount').value) || 0;
  document.getElementById('sumTime').textContent = fmt(timeCost);
  document.getElementById('sumItems').textContent = fmt(itemsCost);
  document.getElementById('sumTotal').textContent = fmt(Math.max(0, timeCost + itemsCost - discount));
}
document.getElementById('mtDiscount').addEventListener('input', () => {
  const t = STATE.tables.find(x => x.id === currentTableId);
  if (t) updateTotals(t);
});

document.getElementById('btnStartTable').addEventListener('click', async () => {
  const customerId = document.getElementById('mtCustomerId').value || null;
  const data = await api('table_start', { body: { id: currentTableId, customer_id: customerId } });
  STATE.tables = data.tables;
  renderTables();
  closeModal('modalTable');
  toast('Đã bắt đầu phiên chơi');
});

async function saveBetNote(note) {
  const data = await api('table_set_bet', { body: { id: currentTableId, note } });
  STATE.tables = data.tables;
  renderTables();
  toast(note ? 'Đã lưu giao kèo' : 'Đã xoá giao kèo');
}
function syncBetChipsActive(note) {
  const parts = note.split('+').map(s => s.trim()).filter(Boolean);
  document.querySelectorAll('#mtBodyBusy .chip[data-bet]').forEach(chip => {
    chip.classList.toggle('active', parts.includes(chip.dataset.bet));
  });
}
document.getElementById('btnSaveBet').addEventListener('click', () => {
  const note = document.getElementById('mtBetNote').value.trim();
  saveBetNote(note);
  syncBetChipsActive(note);
});
document.querySelectorAll('#mtBodyBusy .chip[data-bet]').forEach(chip => {
  chip.addEventListener('click', () => {
    const input = document.getElementById('mtBetNote');
    const parts = input.value.split('+').map(s => s.trim()).filter(Boolean);
    const i = parts.indexOf(chip.dataset.bet);
    if (i >= 0) parts.splice(i, 1); else parts.push(chip.dataset.bet);
    const note = parts.join(' + ');
    input.value = note;
    saveBetNote(note);
    syncBetChipsActive(note);
  });
});
document.getElementById('btnClearBet').addEventListener('click', () => {
  document.getElementById('mtBetNote').value = '';
  saveBetNote('');
  syncBetChipsActive('');
});

document.getElementById('btnCancelSession').addEventListener('click', async () => {
  if (!confirm('Huỷ phiên chơi này? Toàn bộ món đã thêm sẽ được hoàn lại kho.')) return;
  const data = await api('table_cancel', { body: { id: currentTableId } });
  STATE.tables = data.tables;
  STATE.products = data.products;
  renderTables();
  closeModal('modalTable');
  toast('Đã huỷ phiên chơi', 'err');
});

document.getElementById('btnOpenTransfer').addEventListener('click', () => {
  const paymentMethod = document.getElementById('mtPaymentMethod').value;
  const customerId = document.getElementById('mtCustomerIdBusy').value || null;
  if (paymentMethod === 'debt' && !customerId) {
    updatePaymentMethodValidation();
    return toast('Ghi nợ cần chọn hoặc thêm khách hàng cụ thể', 'err');
  }
  const freeTables = STATE.tables.filter(x => x.status === 'trong' && x.id !== currentTableId);
  if (freeTables.length === 0) return toast('Không có bàn trống để chuyển', 'err');
  const select = document.getElementById('transferTargetTable');
  select.innerHTML = '';
  freeTables.forEach(x => {
    const opt = document.createElement('option');
    opt.value = x.id;
    opt.textContent = `${x.name} (${x.type === 'bida' ? 'Bida' : 'Cafe'})`;
    select.appendChild(opt);
  });
  openModal('modalTransferTable');
});

document.getElementById('btnConfirmTransfer').addEventListener('click', async () => {
  const targetId = document.getElementById('transferTargetTable').value;
  if (!targetId) return;
  const paymentMethod = document.getElementById('mtPaymentMethod').value;
  const customerId = document.getElementById('mtCustomerIdBusy').value || null;
  const data = await api('table_transfer', {
    body: { id: currentTableId, target_id: targetId, payment_method: paymentMethod, customer_id: customerId }
  });
  STATE.tables = data.tables;
  STATE.customers = data.customers;
  renderTables();
  closeModal('modalTransferTable');
  closeModal('modalTable');
  toast('Đã chuyển bàn, thanh toán tiền giờ: ' + fmt(data.invoice.total));
  window.open('print/invoice.html?id=' + encodeURIComponent(data.invoice.id), '_blank', 'width=420,height=700');
});

document.getElementById('btnCheckout').addEventListener('click', async () => {
  const discount = Number(document.getElementById('mtDiscount').value) || 0;
  const paymentMethod = document.getElementById('mtPaymentMethod').value;
  const customerId = document.getElementById('mtCustomerIdBusy').value || null;
  if (paymentMethod === 'debt' && !customerId) {
    updatePaymentMethodValidation();
    return toast('Ghi nợ cần chọn hoặc thêm khách hàng cụ thể', 'err');
  }
  const data = await api('table_checkout', {
    body: { id: currentTableId, discount, payment_method: paymentMethod, customer_id: customerId }
  });
  STATE.tables = data.tables;
  STATE.customers = data.customers;
  renderTables();
  closeModal('modalTable');
  toast('Thanh toán thành công: ' + fmt(data.invoice.total));
  window.open('print/invoice.html?id=' + encodeURIComponent(data.invoice.id), '_blank', 'width=420,height=700');
});

/* ===================== PRODUCTS VIEW ===================== */
function renderProducts() {
  const tbody = document.querySelector('#productsTable tbody');
  const q = (document.getElementById('productSearch').value || '').toLowerCase();
  tbody.innerHTML = '';
  STATE.products.filter(p => p.name.toLowerCase().includes(q)).forEach(p => {
    const low = p.stock <= p.low_stock;
    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td><b>${esc(p.name)}</b></td>
      <td>${esc(p.category)}</td>
      <td>${fmt(p.price)}</td>
      <td>${fmtNum(p.stock)}</td>
      <td>${esc(p.unit)}</td>
      <td><span class="pill ${low ? 'low' : 'ok'}">${low ? 'Sắp hết' : 'Còn hàng'}</span></td>
      <td class="row" style="gap:6px;">
        <button class="btn sm ghost" data-stock="+${p.id}">+10</button>
        <button class="btn sm ghost" data-stock="-${p.id}">-1</button>
        <button class="btn sm" data-edit="${p.id}">Sửa</button>
        <button class="btn sm red" data-del="${p.id}">Xoá</button>
      </td>
    `;
    tbody.appendChild(tr);
  });
  tbody.querySelectorAll('[data-edit]').forEach(b => b.addEventListener('click', () => openProductModal(b.dataset.edit)));
  tbody.querySelectorAll('[data-del]').forEach(b => b.addEventListener('click', () => deleteProduct(b.dataset.del)));
  tbody.querySelectorAll('[data-stock]').forEach(b => b.addEventListener('click', () => {
    const raw = b.dataset.stock;
    const sign = raw[0] === '+' ? 1 : -1;
    const id = raw.slice(1);
    const delta = sign * (sign > 0 ? 10 : 1);
    adjustStock(id, delta);
  }));
}
document.getElementById('productSearch').addEventListener('input', renderProducts);

async function adjustStock(id, delta) {
  const data = await api('product_adjust_stock', { body: { id, delta } });
  STATE.products = data.products;
  renderProducts();
}
async function deleteProduct(id) {
  if (!confirm('Xoá sản phẩm này?')) return;
  const data = await api('product_delete', { body: { id } });
  STATE.products = data.products;
  renderProducts();
  toast('Đã xoá sản phẩm', 'err');
}
function openProductModal(id) {
  const p = id ? STATE.products.find(x => x.id === id) : null;
  document.getElementById('prTitle').textContent = p ? 'Sửa sản phẩm' : 'Thêm sản phẩm';
  document.getElementById('prId').value = p ? p.id : '';
  document.getElementById('prName').value = p ? p.name : '';
  document.getElementById('prCategory').value = p ? p.category : '';
  document.getElementById('prPrice').value = p ? p.price : '';
  document.getElementById('prCost').value = p ? p.cost : '';
  document.getElementById('prStock').value = p ? p.stock : 0;
  document.getElementById('prUnit').value = p ? p.unit : '';
  document.getElementById('prLowStock').value = p ? p.low_stock : 10;
  openModal('modalProduct');
}
document.getElementById('btnAddProduct').addEventListener('click', () => openProductModal(null));
document.getElementById('btnSaveProduct').addEventListener('click', async () => {
  const id = document.getElementById('prId').value;
  const payload = {
    name: document.getElementById('prName').value.trim(),
    category: document.getElementById('prCategory').value.trim() || 'Khác',
    price: Number(document.getElementById('prPrice').value) || 0,
    cost: Number(document.getElementById('prCost').value) || 0,
    unit: document.getElementById('prUnit').value.trim() || 'cái',
    low_stock: Number(document.getElementById('prLowStock').value) || 10,
  };
  if (!payload.name) return toast('Vui lòng nhập tên sản phẩm', 'err');
  let data;
  if (id) {
    data = await api('product_update', { body: { id, ...payload } });
  } else {
    payload.stock = Number(document.getElementById('prStock').value) || 0;
    data = await api('product_create', { body: payload });
  }
  STATE.products = data.products;
  renderProducts();
  closeModal('modalProduct');
  toast('Đã lưu sản phẩm');
});

/* ===================== CUSTOMERS VIEW ===================== */
function renderCustomers() {
  const tbody = document.querySelector('#customersTable tbody');
  const q = (document.getElementById('customerSearch').value || '').toLowerCase();
  tbody.innerHTML = '';
  STATE.customers.filter(c => c.name.toLowerCase().includes(q) || (c.phone || '').includes(q)).forEach(c => {
    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td><b>${esc(c.name)}</b></td>
      <td>${esc(c.phone) || '-'}</td>
      <td>${esc(c.card_code) || '-'}</td>
      <td>${fmtNum(c.points)} điểm</td>
      <td style="color:${c.debt > 0 ? 'var(--red)' : 'inherit'}">${fmt(c.debt)}</td>
      <td>${fmt(c.total_spent)}</td>
      <td class="row" style="gap:6px;">
        ${c.debt > 0 ? `<button class="btn sm amber" data-pay="${c.id}">Thu nợ</button>` : ''}
        <button class="btn sm" data-edit="${c.id}">Sửa</button>
        <button class="btn sm red" data-del="${c.id}">Xoá</button>
      </td>
    `;
    tbody.appendChild(tr);
  });
  tbody.querySelectorAll('[data-edit]').forEach(b => b.addEventListener('click', () => openCustomerModal(b.dataset.edit)));
  tbody.querySelectorAll('[data-del]').forEach(b => b.addEventListener('click', () => deleteCustomer(b.dataset.del)));
  tbody.querySelectorAll('[data-pay]').forEach(b => b.addEventListener('click', () => openPayDebtModal(b.dataset.pay)));
}
document.getElementById('customerSearch').addEventListener('input', renderCustomers);

function openCustomerModal(id, prefillName = '') {
  const c = id ? STATE.customers.find(x => x.id === id) : null;
  document.getElementById('cuTitle').textContent = c ? 'Sửa khách hàng' : 'Thêm khách hàng';
  document.getElementById('cuId').value = c ? c.id : '';
  document.getElementById('cuName').value = c ? c.name : prefillName;
  document.getElementById('cuPhone').value = c ? c.phone : '';
  document.getElementById('cuCard').value = c ? c.card_code : '';
  openModal('modalCustomer');
  document.getElementById('cuName').focus();
}
document.getElementById('btnAddCustomer').addEventListener('click', () => openCustomerModal(null));
document.getElementById('btnSaveCustomer').addEventListener('click', async () => {
  const id = document.getElementById('cuId').value;
  const payload = {
    name: document.getElementById('cuName').value.trim(),
    phone: document.getElementById('cuPhone').value.trim(),
    card_code: document.getElementById('cuCard').value.trim(),
  };
  if (!payload.name) return toast('Vui lòng nhập tên khách hàng', 'err');
  const data = await api(id ? 'customer_update' : 'customer_create', { body: id ? { id, ...payload } : payload });
  STATE.customers = data.customers;
  renderCustomers();
  closeModal('modalCustomer');
  toast('Đã lưu khách hàng');

  if (!id && pendingPicker) {
    const created = STATE.customers[STATE.customers.length - 1];
    pendingPicker.select(created);
    pendingPicker = null;
    updatePaymentMethodValidation();
  }
});
async function deleteCustomer(id) {
  if (!confirm('Xoá khách hàng này?')) return;
  const data = await api('customer_delete', { body: { id } });
  STATE.customers = data.customers;
  renderCustomers();
  toast('Đã xoá khách hàng', 'err');
}
function openPayDebtModal(id) {
  const c = STATE.customers.find(x => x.id === id);
  document.getElementById('pdId').value = id;
  document.getElementById('pdName').textContent = c.name;
  document.getElementById('pdCurrentDebt').textContent = fmt(c.debt);
  document.getElementById('pdAmount').value = c.debt;
  document.getElementById('pdNote').value = '';
  openModal('modalPayDebt');
}
document.getElementById('btnPayDebt').addEventListener('click', async () => {
  const id = document.getElementById('pdId').value;
  const amount = Number(document.getElementById('pdAmount').value) || 0;
  if (amount <= 0) return toast('Số tiền thu nợ phải lớn hơn 0', 'err');
  const note = document.getElementById('pdNote').value.trim();
  const data = await api('customer_pay_debt', { body: { id, amount, note } });
  STATE.customers = data.customers;
  renderCustomers();
  if (document.getElementById('view-debts').classList.contains('active')) renderDebts();
  closeModal('modalPayDebt');
  toast('Đã ghi nhận thu nợ');
});

/* ===================== DEBTS VIEW ===================== */
function todayStr() { return new Date().toISOString().slice(0, 10); }

async function renderDebts() {
  const ledgerData = await api('debt_ledger_list');
  const ledger = ledgerData.ledger;
  const today = todayStr();

  const debtors = STATE.customers.filter(c => c.debt > 0).sort((a, b) => b.debt - a.debt);
  const totalDebt = debtors.reduce((s, c) => s + c.debt, 0);
  const chargedToday = ledger.filter(e => e.type === 'charge' && e.created_at.slice(0, 10) === today).reduce((s, e) => s + e.amount, 0);
  const paidToday = ledger.filter(e => e.type === 'payment' && e.created_at.slice(0, 10) === today).reduce((s, e) => s + e.amount, 0);

  document.getElementById('debtStats').innerHTML = `
    <div class="stat-card"><div class="label">Tổng công nợ hiện tại</div><div class="value red">${fmt(totalDebt)}</div></div>
    <div class="stat-card"><div class="label">Số khách đang nợ</div><div class="value">${fmtNum(debtors.length)}</div></div>
    <div class="stat-card"><div class="label">Phát sinh nợ hôm nay</div><div class="value amber">${fmt(chargedToday)}</div></div>
    <div class="stat-card"><div class="label">Đã thu nợ hôm nay</div><div class="value green">${fmt(paidToday)}</div></div>
  `;

  const lastChargeByCustomer = {};
  ledger.filter(e => e.type === 'charge').forEach(e => {
    if (!lastChargeByCustomer[e.customer_id] || e.created_at > lastChargeByCustomer[e.customer_id]) {
      lastChargeByCustomer[e.customer_id] = e.created_at;
    }
  });

  const tbody = document.querySelector('#debtsTable tbody');
  tbody.innerHTML = debtors.map(c => `
    <tr>
      <td><b>${esc(c.name)}</b></td>
      <td>${esc(c.phone) || '-'}</td>
      <td style="color:var(--red);font-weight:700;">${fmt(c.debt)}</td>
      <td>${lastChargeByCustomer[c.id] ? new Date(lastChargeByCustomer[c.id]).toLocaleString('vi-VN') : '-'}</td>
      <td class="row" style="gap:6px;">
        <button class="btn sm amber" data-pay="${c.id}">Thu nợ</button>
        <button class="btn sm ghost" data-hist="${c.id}">Lịch sử</button>
      </td>
    </tr>
  `).join('') || '<tr><td colspan="5" class="empty-hint">🎉 Không có khách nào đang nợ</td></tr>';

  tbody.querySelectorAll('[data-pay]').forEach(b => b.addEventListener('click', () => openPayDebtModal(b.dataset.pay)));
  tbody.querySelectorAll('[data-hist]').forEach(b => b.addEventListener('click', () => openDebtHistory(b.dataset.hist)));
}

async function openDebtHistory(customerId) {
  const c = STATE.customers.find(x => x.id === customerId);
  document.getElementById('dhTitle').textContent = 'Lịch sử công nợ — ' + (c ? c.name : '');
  const data = await api('debt_ledger_list', { params: { customer_id: customerId } });
  const entries = data.ledger.slice().reverse();
  document.querySelector('#debtHistoryTable tbody').innerHTML = entries.map(e => `
    <tr>
      <td>${new Date(e.created_at).toLocaleString('vi-VN')}</td>
      <td>${e.type === 'charge' ? '📌 Ghi nợ' : '💰 Thu nợ'}</td>
      <td style="color:${e.type === 'charge' ? 'var(--red)' : 'var(--green)'};font-weight:700;">${e.type === 'charge' ? '+' : '-'}${fmt(e.amount)}</td>
      <td>${fmt(e.balance_after)}</td>
      <td>${e.invoice_id ? 'HĐ ' + esc(e.invoice_id) : esc(e.note) || '-'}</td>
    </tr>
  `).join('') || '<tr><td colspan="5" class="empty-hint">Chưa có giao dịch nào</td></tr>';
  openModal('modalDebtHistory');
}

const manualDebtPicker = setupCustomerPicker({
  inputId: 'mdCustomerInput', hiddenId: 'mdCustomerId', listId: 'mdCustomerList', addBtnId: 'btnQuickAddManualDebt'
});
document.getElementById('btnManualDebt').addEventListener('click', () => {
  manualDebtPicker.clear();
  manualDebtPicker.highlightRequired(false);
  document.getElementById('mdAmount').value = '';
  document.getElementById('mdNote').value = '';
  openModal('modalManualDebt');
});
document.getElementById('btnSaveManualDebt').addEventListener('click', async () => {
  const customerId = document.getElementById('mdCustomerId').value;
  const amount = Number(document.getElementById('mdAmount').value) || 0;
  const note = document.getElementById('mdNote').value.trim();
  if (!customerId) {
    manualDebtPicker.highlightRequired(true);
    return toast('Vui lòng chọn hoặc thêm khách hàng cụ thể', 'err');
  }
  if (amount <= 0) return toast('Số tiền ghi nợ phải lớn hơn 0', 'err');
  const data = await api('debt_manual_charge', { body: { customer_id: customerId, amount, note } });
  STATE.customers = data.customers;
  closeModal('modalManualDebt');
  renderDebts();
  toast('Đã ghi nợ thủ công');
});

/* ===================== CONVERT INVOICE TO DEBT ===================== */
const convertDebtPicker = setupCustomerPicker({
  inputId: 'cdCustomerInput', hiddenId: 'cdCustomerId', listId: 'cdCustomerList', addBtnId: 'btnQuickAddConvertDebt'
});
function openConvertDebtModal(invoice) {
  document.getElementById('cdInvoiceId').value = invoice.id;
  document.getElementById('cdInvoiceLabel').textContent = invoice.id + ' — ' + invoice.table_name;
  document.getElementById('cdAmount').textContent = fmt(invoice.total);
  const c = invoice.customer_id ? STATE.customers.find(x => x.id === invoice.customer_id) : null;
  convertDebtPicker.select(c || null);
  convertDebtPicker.highlightRequired(false);
  openModal('modalConvertDebt');
}
document.getElementById('btnSaveConvertDebt').addEventListener('click', async () => {
  const id = document.getElementById('cdInvoiceId').value;
  const customerId = document.getElementById('cdCustomerId').value;
  if (!customerId) {
    convertDebtPicker.highlightRequired(true);
    return toast('Vui lòng chọn hoặc thêm khách hàng cụ thể để ghi nợ', 'err');
  }
  const data = await api('invoice_convert_to_debt', { body: { id, customer_id: customerId } });
  STATE.customers = data.customers;
  closeModal('modalConvertDebt');
  toast('Đã chuyển hoá đơn sang ghi nợ');
  runReport();
});

/* ===================== REPORTS VIEW ===================== */
function setDefaultReportDates() {
  const to = document.getElementById('reportTo');
  const from = document.getElementById('reportFrom');
  if (!to.value) to.value = new Date().toISOString().slice(0, 10);
  if (!from.value) {
    const d = new Date(); d.setDate(d.getDate() - 6);
    from.value = d.toISOString().slice(0, 10);
  }
}
document.getElementById('btnRunReport').addEventListener('click', runReport);

async function runReport() {
  const from = document.getElementById('reportFrom').value;
  const to = document.getElementById('reportTo').value;
  const data = await api('invoices_list', { params: { from: from ? from + 'T00:00:00+00:00' : '', to } });
  const invoices = data.invoices;

  const totalRevenue = invoices.reduce((s, i) => s + i.total, 0);
  const totalTime = invoices.reduce((s, i) => s + i.time_cost, 0);
  const totalItems = invoices.reduce((s, i) => s + i.items_cost, 0);
  const totalDebt = invoices.reduce((s, i) => s + i.debt_added, 0);

  document.getElementById('reportStats').innerHTML = `
    <div class="stat-card"><div class="label">Tổng doanh thu</div><div class="value green">${fmt(totalRevenue)}</div></div>
    <div class="stat-card"><div class="label">Số hoá đơn</div><div class="value">${fmtNum(invoices.length)}</div></div>
    <div class="stat-card"><div class="label">Doanh thu giờ chơi</div><div class="value amber">${fmt(totalTime)}</div></div>
    <div class="stat-card"><div class="label">Doanh thu đồ uống</div><div class="value amber">${fmt(totalItems)}</div></div>
    <div class="stat-card"><div class="label">Phát sinh công nợ</div><div class="value red">${fmt(totalDebt)}</div></div>
  `;

  // chart by day
  const byDay = {};
  invoices.forEach(i => {
    const day = i.created_at.slice(0, 10);
    byDay[day] = (byDay[day] || 0) + i.total;
  });
  const days = Object.keys(byDay).sort();
  const max = Math.max(1, ...days.map(d => byDay[d]));
  let chartHtml = '<div style="display:flex;align-items:flex-end;gap:10px;height:160px;">';
  days.forEach(d => {
    const h = Math.max(4, Math.round((byDay[d] / max) * 140));
    chartHtml += `<div style="flex:1;text-align:center;">
      <div style="height:140px;display:flex;align-items:flex-end;">
        <div title="${fmt(byDay[d])}" style="width:100%;height:${h}px;background:linear-gradient(180deg,var(--primary),var(--primary-dark));border-radius:6px 6px 0 0;"></div>
      </div>
      <div style="font-size:11px;color:var(--text-dim);margin-top:6px;">${d.slice(5)}</div>
    </div>`;
  });
  chartHtml += '</div>';
  document.getElementById('reportChart').innerHTML = days.length ? chartHtml : '<div class="empty-hint">Chưa có dữ liệu trong khoảng này</div>';

  // top products
  const prodMap = {};
  invoices.forEach(inv => inv.items.forEach(it => {
    if (!prodMap[it.name]) prodMap[it.name] = { qty: 0, revenue: 0 };
    prodMap[it.name].qty += it.qty;
    prodMap[it.name].revenue += it.qty * it.price;
  }));
  const topProducts = Object.entries(prodMap).sort((a, b) => b[1].revenue - a[1].revenue).slice(0, 10);
  document.querySelector('#topProductsTable tbody').innerHTML = topProducts.map(([name, v]) =>
    `<tr><td>${esc(name)}</td><td>${fmtNum(v.qty)}</td><td>${fmt(v.revenue)}</td></tr>`
  ).join('') || '<tr><td colspan="3" class="empty-hint">Không có dữ liệu</td></tr>';

  // invoice list
  STATE.reportInvoices = invoices;
  document.querySelector('#invoicesTable tbody').innerHTML = invoices.slice().reverse().map(i => `
    <tr>
      <td>${esc(i.id)}</td>
      <td>${esc(i.table_name)}</td>
      <td>${esc(i.customer_name)}</td>
      <td>${fmt(i.time_cost)}</td>
      <td>${fmt(i.items_cost)}</td>
      <td><b>${fmt(i.total)}</b></td>
      <td>${i.payment_method === 'debt' ? '📒 Ghi nợ' : '💵 Tiền mặt'}</td>
      <td>${new Date(i.created_at).toLocaleString('vi-VN')}</td>
      <td style="white-space:nowrap;">
        <button class="btn sm ghost" onclick="window.open('print/invoice.html?id=${i.id}','_blank','width=420,height=700')">In lại</button>
        ${i.payment_method !== 'debt' ? `<button class="btn sm amber" data-convert-debt="${i.id}" style="margin-left:6px;">Ghi nợ</button>` : ''}
      </td>
    </tr>
  `).join('') || '<tr><td colspan="9" class="empty-hint">Không có hoá đơn</td></tr>';
  document.querySelectorAll('[data-convert-debt]').forEach(b => b.addEventListener('click', () => {
    const inv = STATE.reportInvoices.find(x => x.id === b.dataset.convertDebt);
    if (inv) openConvertDebtModal(inv);
  }));
}

/* ===================== SETTINGS VIEW ===================== */
function renderSettings() {
  const s = STATE.settings;
  document.getElementById('setShopName').value = s.shop_name || '';
  document.getElementById('setAddress').value = s.address || '';
  document.getElementById('setPhone').value = s.phone || '';
  document.getElementById('setPointRate').value = s.point_rate || 10000;
  document.getElementById('setRoundTo').value = s.round_to || 500;
  document.getElementById('setBankId').value = s.bank_id || '';
  document.getElementById('setBankAccountNo').value = s.bank_account_no || '';
  document.getElementById('setBankAccountName').value = s.bank_account_name || '';
  renderTablesManage();
  renderLicenseInfo();
}

async function renderLicenseInfo() {
  const state = await fetchAuthState();
  const lic = state.license || {};
  const stateLabel = { active: '🟢 Đang hoạt động', expired: '🔴 Đã hết hạn', invalid: '⚠️ Không hợp lệ', missing: '⚪ Chưa kích hoạt', revoked: '⛔ Đã bị thu hồi' }[lic.state] || lic.state;
  const box = document.getElementById('licenseInfoBox');
  box.innerHTML = `
    <div class="row between" style="margin-bottom:6px;"><span>Trạng thái</span><b style="color:var(--text);">${stateLabel}</b></div>
    <div class="row between" style="margin-bottom:6px;"><span>Khách hàng được cấp phép</span><b style="color:var(--text);">${lic.customer || '—'}</b></div>
    <div class="row between" style="margin-bottom:6px;"><span>Ngày hết hạn</span><b style="color:var(--text);">${lic.expires_at ? new Date(lic.expires_at).toLocaleDateString('vi-VN') : (lic.state === 'active' ? 'Vĩnh viễn' : '—')}</b></div>
    <div class="row between"><span>Giới hạn số bàn</span><b style="color:var(--text);">${lic.max_tables ?? 'Không giới hạn'}</b></div>
  `;
}
document.getElementById('btnChangePassword').addEventListener('click', async () => {
  const oldPassword = document.getElementById('pwOld').value;
  const newPassword = document.getElementById('pwNew').value;
  if (!oldPassword || !newPassword) return toast('Vui lòng nhập đủ mật khẩu cũ và mới', 'err');
  await api('auth_change_password', { body: { old_password: oldPassword, new_password: newPassword } });
  document.getElementById('pwOld').value = '';
  document.getElementById('pwNew').value = '';
  toast('Đã đổi mật khẩu');
});
document.getElementById('btnOpenActivate').addEventListener('click', () => {
  document.getElementById('actLicenseKey').value = '';
  openModal('modalActivateLicense');
});
document.getElementById('btnApplyLicense').addEventListener('click', async () => {
  const key = document.getElementById('actLicenseKey').value.trim();
  if (!key) return toast('Vui lòng dán mã bản quyền', 'err');
  await api('license_activate', { body: { key } });
  closeModal('modalActivateLicense');
  renderLicenseInfo();
  const state = await fetchAuthState();
  updateLicenseBanner(state.license);
  toast('Đã kích hoạt bản quyền');
});
document.getElementById('btnSaveSettings').addEventListener('click', async () => {
  const payload = {
    shop_name: document.getElementById('setShopName').value.trim(),
    address: document.getElementById('setAddress').value.trim(),
    phone: document.getElementById('setPhone').value.trim(),
    point_rate: Number(document.getElementById('setPointRate').value) || 10000,
    round_to: Number(document.getElementById('setRoundTo').value) || 500,
    bank_id: document.getElementById('setBankId').value,
    bank_account_no: document.getElementById('setBankAccountNo').value.trim(),
    bank_account_name: document.getElementById('setBankAccountName').value.trim().toUpperCase(),
  };
  const data = await api('update_settings', { body: payload });
  STATE.settings = data.settings;
  document.getElementById('brandName').textContent = STATE.settings.shop_name;
  toast('Đã lưu cài đặt');
});

function renderTablesManage() {
  const tbody = document.querySelector('#tablesManageTable tbody');
  tbody.innerHTML = STATE.tables.map(t => `
    <tr>
      <td><span class="tc-icon-mini" style="${t.color ? `background:${esc(t.color)}33;` : ''}">${esc(t.icon) || (t.type === 'bida' ? '🎱' : '☕')}</span></td>
      <td><b>${esc(t.name)}</b></td>
      <td>${t.type === 'bida' ? 'Bida' : 'Cafe'}</td>
      <td>${t.hourly_rate > 0 ? fmt(t.hourly_rate) : '—'}</td>
      <td><span class="badge ${t.status === 'dang_choi' ? 'busy' : 'free'}">${t.status === 'dang_choi' ? 'Đang chơi' : 'Trống'}</span></td>
      <td class="row" style="gap:6px;">
        <button class="btn sm" data-edit-t="${t.id}" ${t.status !== 'trong' ? 'disabled' : ''}>Sửa</button>
        <button class="btn sm red" data-del-t="${t.id}" ${t.status !== 'trong' ? 'disabled' : ''}>Xoá</button>
      </td>
    </tr>
  `).join('');
  tbody.querySelectorAll('[data-edit-t]').forEach(b => b.addEventListener('click', () => openTableFormModal(b.dataset.editT)));
  tbody.querySelectorAll('[data-del-t]').forEach(b => b.addEventListener('click', () => deleteTable(b.dataset.delT)));
}
document.getElementById('btnAddTable').addEventListener('click', () => openTableFormModal(null));
function openTableFormModal(id) {
  const t = id ? STATE.tables.find(x => x.id === id) : null;
  document.getElementById('tfTitle').textContent = t ? 'Sửa bàn' : 'Thêm bàn';
  document.getElementById('tfId').value = t ? t.id : '';
  document.getElementById('tfName').value = t ? t.name : '';
  document.getElementById('tfType').value = t ? t.type : 'bida';
  document.getElementById('tfRate').value = t ? t.hourly_rate : 25000;
  document.getElementById('tfIcon').value = t && t.icon ? t.icon : '';
  document.getElementById('tfColor').value = t && t.color ? t.color : '';
  document.getElementById('tfColorPicker').value = t && t.color ? t.color : '#2563eb';
  syncTableRateField();
  openModal('modalTableForm');
}
function syncTableRateField() {
  const isCafe = document.getElementById('tfType').value === 'cafe';
  document.getElementById('tfRateField').style.display = isCafe ? 'none' : '';
}
document.getElementById('tfType').addEventListener('change', () => {
  if (document.getElementById('tfType').value === 'cafe') document.getElementById('tfRate').value = 0;
  else if (Number(document.getElementById('tfRate').value) === 0) document.getElementById('tfRate').value = 25000;
  syncTableRateField();
});
document.getElementById('tfColorPicker').addEventListener('input', () => {
  document.getElementById('tfColor').value = document.getElementById('tfColorPicker').value;
});
document.getElementById('btnClearTableColor').addEventListener('click', () => {
  document.getElementById('tfColor').value = '';
  document.getElementById('tfColorPicker').value = '#2563eb';
});
document.getElementById('btnSaveTable').addEventListener('click', async () => {
  const id = document.getElementById('tfId').value;
  const payload = {
    name: document.getElementById('tfName').value.trim(),
    type: document.getElementById('tfType').value,
    hourly_rate: Number(document.getElementById('tfRate').value) || 0,
    icon: document.getElementById('tfIcon').value || null,
    color: document.getElementById('tfColor').value || null,
  };
  if (!payload.name) return toast('Vui lòng nhập tên bàn', 'err');
  const data = await api(id ? 'table_update' : 'table_create', { body: id ? { id, ...payload } : payload });
  STATE.tables = data.tables;
  renderTablesManage();
  renderTables();
  closeModal('modalTableForm');
  toast('Đã lưu bàn');
});
async function deleteTable(id) {
  if (!confirm('Xoá bàn này?')) return;
  const data = await api('table_delete', { body: { id } });
  STATE.tables = data.tables;
  renderTablesManage();
  renderTables();
  toast('Đã xoá bàn', 'err');
}

/* ===================== INIT ===================== */
(async () => {
  const state = await guardAuth();
  if (!state) return;
  loadState();
  setInterval(loadState, 15000); // đồng bộ lại dữ liệu định kỳ (đa thiết bị)
  setInterval(async () => {
    const s = await fetchAuthState();
    if (!s.logged_in || !s.license || s.license.state !== 'active') { location.href = 'login.html'; return; }
    updateLicenseBanner(s.license);
  }, 60000); // phát hiện đăng xuất / hết hạn bản quyền giữa chừng
})();
