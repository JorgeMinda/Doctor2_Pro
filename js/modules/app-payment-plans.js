/**
 * app-payment-plans.js - Plan de Pagos: creación, cuotas y cobro idempotente.
 */
import { state, api } from './app-state.js';
import { el, apiFetch, showToast } from './app-utils.js';

let plans = [];
let loading = false;
let listenersReady = false;

function canManagePlans() {
  // Todos los roles autenticados pueden gestionar y cobrar planes.
  return !!state.user;
}

function plansEndpoint() {
  return api.paymentPlans || 'api/payment-plans.php';
}

function money(value) {
  return `$${(parseFloat(value) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2 })}`;
}

function formatDate(value) {
  if (!value) return '—';
  const d = new Date(`${value}T00:00:00`);
  if (isNaN(d.getTime())) return value;
  return d.toLocaleDateString('es-AR');
}

function newId(prefix) {
  const random = (typeof crypto !== 'undefined' && crypto.randomUUID)
    ? crypto.randomUUID().replace(/-/g, '')
    : `${Date.now()}${Math.random().toString(16).slice(2)}`;
  return `${prefix}_${random}`;
}

function statusBadge(status) {
  const s = String(status || '').toUpperCase();
  const map = {
    ACTIVE: ['Activo', '#0ea5e9'],
    COMPLETED: ['Completado', '#10b981'],
    CANCELLED: ['Cancelado', '#ef4444'],
    PENDING: ['Pendiente', '#f59e0b'],
    PARTIAL: ['Parcial', '#f59e0b'],
    PAID: ['Pagada', '#10b981']
  };
  const [label, color] = map[s] || [s || '—', '#64748b'];
  return `<span style="display:inline-block; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; color:${color}; background:${color}1a; border:1px solid ${color}55;">${label}</span>`;
}

export async function loadPaymentPlans() {
  if (loading) return;
  loading = true;
  try {
    const res = await apiFetch(plansEndpoint());
    plans = Array.isArray(res.plans) ? res.plans : [];
  } catch (err) {
    console.error('Error cargando planes de pago:', err);
    plans = [];
  } finally {
    loading = false;
    const host = el('treasuryTabContent');
    if (host && el('treasuryView')) {
      // Solo re-renderiza si la pestaña activa sigue siendo la de planes.
      if (host.querySelector('#paymentPlansTabContent')) {
        host.innerHTML = renderPaymentPlansTab();
      }
    }
  }
}

export function renderPaymentPlansTab() {
  const totalPlans = plans.length;
  const active = plans.filter(p => String(p.status).toUpperCase() === 'ACTIVE').length;
  const totalBalance = plans.reduce((acc, p) => acc + (parseFloat(p.balance_amount) || 0), 0);

  return `
    <div id="paymentPlansTabContent">
      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px; background:var(--bg-page); padding:12px 16px; border-radius:10px; border:1px solid var(--border);">
        <div style="display:flex; gap:18px; flex-wrap:wrap; align-items:center;">
          <span class="muted" style="font-size:0.85rem;"><strong>${totalPlans}</strong> planes</span>
          <span class="muted" style="font-size:0.85rem;"><strong>${active}</strong> activos</span>
          <span class="muted" style="font-size:0.85rem;">Saldo pendiente: <strong style="color:var(--danger);">${money(totalBalance)}</strong></span>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
          <button class="ghost" id="refreshPlansBtn"><i class="fas fa-rotate"></i> Actualizar</button>
          ${canManagePlans() ? `<button class="primary" id="openPlanModalBtn"><i class="fas fa-plus"></i> Nuevo Plan de Pago</button>` : ''}
        </div>
      </div>

      ${plans.length === 0 ? `
        <div style="text-align:center; padding:40px; background:var(--bg-page); border-radius:12px; border:1px dashed var(--border);">
          <i class="fas fa-calendar-check" style="font-size:2.5rem; color:var(--muted); margin-bottom:12px;"></i>
          <h4 style="margin:0 0 6px;">Todavía no hay planes de pago</h4>
          <p class="muted" style="margin:0; font-size:0.9rem;">Creá un plan para dividir un tratamiento en cuotas y cobrarlas de forma trazable.</p>
        </div>
      ` : `
        <div class="table-responsive">
          <table>
            <thead>
              <tr>
                <th>Paciente</th>
                <th>Plan</th>
                <th>Cuotas</th>
                <th>Total</th>
                <th>Pagado</th>
                <th>Saldo</th>
                <th>Estado</th>
                <th>Acciones</th>
              </tr>
            </thead>
            <tbody>
              ${plans.map(plan => {
                const paidCount = (plan.installments || []).filter(i => String(i.status).toUpperCase() === 'PAID').length;
                return `
                  <tr>
                    <td><strong>${plan.patient_name || 'Paciente'}</strong></td>
                    <td>
                      <div style="font-weight:600;">${plan.frequency === 'WEEKLY' ? 'Semanal' : plan.frequency === 'BIWEEKLY' ? 'Quincenal' : 'Mensual'}</div>
                      <small class="muted">Inicio: ${formatDate(plan.start_date)}</small>
                    </td>
                    <td>${paidCount}/${plan.installments_count || (plan.installments || []).length}</td>
                    <td>${money(plan.total)}</td>
                    <td style="color:var(--success); font-weight:700;">${money(plan.paid_amount)}</td>
                    <td style="color:${(parseFloat(plan.balance_amount) || 0) > 0 ? 'var(--danger)' : 'var(--success)'}; font-weight:700;">${money(plan.balance_amount)}</td>
                    <td>${statusBadge(plan.status)}</td>
                    <td>
                      <button class="ghost btn-plan-detail" data-plan-id="${plan.id}" title="Ver cuotas"><i class="fas fa-list"></i></button>
                    </td>
                  </tr>
                `;
              }).join('')}
            </tbody>
          </table>
        </div>
      `}
    </div>
  `;
}

function ensurePlanModal() {
  let modal = el('paymentPlanModal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'paymentPlanModal';
    modal.className = 'modal hidden';
    document.body.appendChild(modal);
  }
  return modal;
}

function openCreatePlanModal() {
  if (!canManagePlans()) return;
  const modal = ensurePlanModal();
  const patients = Array.isArray(state.patients) ? state.patients : [];
  const today = new Date().toISOString().slice(0, 10);

  modal.innerHTML = `
    <div class="modal-body" style="max-width:620px;">
      <div class="modal-head" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
        <div>
          <p class="muted" style="margin:0; font-size:0.85rem;"><i class="fas fa-calendar-check"></i> Financiación de Tratamientos</p>
          <h3 style="margin:2px 0 0;"><i class="fas fa-plus-circle"></i> Nuevo Plan de Pago</h3>
        </div>
        <button id="closePlanModal" class="ghost"><i class="fas fa-times"></i></button>
      </div>

      <div class="grid-2" style="gap:12px; margin-bottom:12px;">
        <label class="field">
          <span>Paciente *</span>
          <input id="planPatientName" list="planPatientsDatalist" placeholder="Nombre del paciente">
          <datalist id="planPatientsDatalist">
            ${patients.map(p => `<option value="${p.name}" data-id="${p.id}">${p.name} - DNI: ${p.dni || 'S/N'}</option>`).join('')}
          </datalist>
        </label>
        <label class="field">
          <span>Monto total ($) *</span>
          <input type="number" id="planTotal" min="0.01" step="0.01" placeholder="Ej: 120000">
        </label>
      </div>

      <div class="grid-2" style="gap:12px; margin-bottom:12px;">
        <label class="field">
          <span>Cantidad de cuotas *</span>
          <input type="number" id="planInstallmentsCount" min="1" max="60" step="1" value="3">
        </label>
        <label class="field">
          <span>Frecuencia</span>
          <select id="planFrequency">
            <option value="MONTHLY">Mensual</option>
            <option value="BIWEEKLY">Quincenal</option>
            <option value="WEEKLY">Semanal</option>
          </select>
        </label>
      </div>

      <div class="grid-2" style="gap:12px; margin-bottom:12px;">
        <label class="field">
          <span>Fecha de inicio *</span>
          <input type="date" id="planStartDate" value="${today}">
        </label>
        <label class="field">
          <span>Notas</span>
          <input type="text" id="planNotes" placeholder="Ej: Ortodoncia, 6 controles">
        </label>
      </div>

      <div id="planPreview" style="background:var(--bg-page); border:1px solid var(--border); border-radius:10px; padding:12px; margin-bottom:16px; font-size:0.88rem;">
        <span class="muted">Las cuotas se calculan automáticamente en el servidor.</span>
      </div>

      <div style="display:flex; justify-content:flex-end; gap:10px;">
        <button id="cancelPlanModal" class="ghost">Cancelar</button>
        <button id="savePlanBtn" class="primary"><i class="fas fa-check"></i> Crear Plan</button>
      </div>
    </div>
  `;

  modal.classList.remove('hidden');
  modal.querySelector('#closePlanModal')?.addEventListener('click', () => modal.classList.add('hidden'));
  modal.querySelector('#cancelPlanModal')?.addEventListener('click', () => modal.classList.add('hidden'));

  const totalInput = modal.querySelector('#planTotal');
  const countInput = modal.querySelector('#planInstallmentsCount');
  const preview = modal.querySelector('#planPreview');
  const updatePreview = () => {
    const total = parseFloat(totalInput?.value) || 0;
    const count = parseInt(countInput?.value) || 0;
    if (total <= 0 || count <= 0) {
      preview.innerHTML = '<span class="muted">Las cuotas se calculan automáticamente en el servidor.</span>';
      return;
    }
    const cents = Math.round(total * 100);
    const base = Math.floor(cents / count);
    const rem = cents % count;
    const last = base + rem;
    preview.innerHTML = `
      <div style="display:flex; justify-content:space-between;"><span>Cuota estimada:</span><strong>${money(base / 100)}</strong></div>
      ${rem ? `<div style="display:flex; justify-content:space-between;"><span>Última cuota:</span><strong>${money(last / 100)}</strong></div>` : ''}
      <small class="muted">El servidor recalcula los centavos para que la suma sea exacta.</small>
    `;
  };
  totalInput?.addEventListener('input', updatePreview);
  countInput?.addEventListener('input', updatePreview);

  modal.querySelector('#savePlanBtn')?.addEventListener('click', async () => {
    const saveButton = modal.querySelector('#savePlanBtn');
    if (saveButton?.disabled) return;

    const patientName = modal.querySelector('#planPatientName')?.value.trim();
    const patientMatch = patients.find(p => p.name.toLowerCase() === String(patientName).toLowerCase());
    const total = parseFloat(modal.querySelector('#planTotal')?.value);
    const count = parseInt(modal.querySelector('#planInstallmentsCount')?.value);
    const startDate = modal.querySelector('#planStartDate')?.value;
    const frequency = modal.querySelector('#planFrequency')?.value;
    const notes = modal.querySelector('#planNotes')?.value.trim();

    if (!patientName || !total || total <= 0 || !count || count < 1 || !startDate) {
      showToast('Completá paciente, monto, cuotas y fecha de inicio', 'warning');
      return;
    }

    if (saveButton) saveButton.disabled = true;
    try {
      const res = await apiFetch(plansEndpoint(), {
        method: 'POST',
        body: JSON.stringify({
          action: 'create',
          patient_id: patientMatch?.id || null,
          patient_name: patientName,
          total,
          installments_count: count,
          start_date: startDate,
          frequency,
          notes
        })
      });
      if (res?.success) {
        showToast('Plan de pago creado correctamente', 'success');
        modal.classList.add('hidden');
        await loadPaymentPlans();
        if (res.plan) openPlanDetail(res.plan);
      }
    } catch (err) {
      showToast(err.message || 'Error al crear el plan de pago', 'error');
    } finally {
      if (saveButton) saveButton.disabled = false;
    }
  });
}

function openPlanDetail(plan) {
  const modal = ensurePlanModal();
  const installments = Array.isArray(plan.installments) ? plan.installments : [];
  const balance = parseFloat(plan.balance_amount) || 0;

  modal.innerHTML = `
    <div class="modal-body" style="max-width:760px; max-height:90vh; overflow-y:auto;">
      <div class="modal-head" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
        <div>
          <p class="muted" style="margin:0; font-size:0.85rem;">Plan de Pago · ${plan.patient_name || 'Paciente'}</p>
          <h3 style="margin:2px 0 0;"><i class="fas fa-calendar-check"></i> Cuotas del Plan</h3>
        </div>
        <button id="closePlanDetail" class="ghost"><i class="fas fa-times"></i></button>
      </div>

      <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:10px; background:var(--bg-page); padding:12px; border-radius:10px; margin-bottom:16px;">
        <div style="text-align:center;"><span class="muted" style="font-size:0.75rem; display:block;">Total</span><strong>${money(plan.total)}</strong></div>
        <div style="text-align:center;"><span class="muted" style="font-size:0.75rem; display:block;">Pagado</span><strong style="color:var(--success);">${money(plan.paid_amount)}</strong></div>
        <div style="text-align:center;"><span class="muted" style="font-size:0.75rem; display:block;">Saldo</span><strong style="color:${balance > 0 ? 'var(--danger)' : 'var(--success)'};">${money(balance)}</strong></div>
      </div>

      <div class="table-responsive" style="margin-bottom:16px;">
        <table>
          <thead>
            <tr><th>#</th><th>Vencimiento</th><th>Importe</th><th>Pagado</th><th>Estado</th><th>Acción</th></tr>
          </thead>
          <tbody>
            ${installments.map(inst => {
              const instBalance = parseFloat(inst.balance_amount) || Math.max(0, (parseFloat(inst.amount) || 0) - (parseFloat(inst.paid_amount) || 0));
              const canPay = canManagePlans() && instBalance > 0.005 && String(plan.status).toUpperCase() !== 'CANCELLED';
              return `
                <tr>
                  <td><strong>${inst.number}</strong></td>
                  <td>${formatDate(inst.due_date)}</td>
                  <td>${money(inst.amount)}</td>
                  <td>${money(inst.paid_amount)}</td>
                  <td>${statusBadge(inst.status)}</td>
                  <td>
                    ${canPay
                      ? `<button class="primary btn-pay-installment" data-plan-id="${plan.id}" data-installment-id="${inst.id}" style="padding:5px 10px; font-size:0.78rem;"><i class="fas fa-hand-holding-dollar"></i> Cobrar</button>`
                      : '<span class="muted" style="font-size:0.78rem;">—</span>'}
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>

      <div style="display:flex; justify-content:space-between; align-items:center;">
        <small class="muted">${plan.notes ? `Notas: ${plan.notes}` : ''}</small>
        <button id="closePlanDetailBtn" class="ghost">Cerrar</button>
      </div>
    </div>
  `;

  modal.classList.remove('hidden');
  modal.querySelector('#closePlanDetail')?.addEventListener('click', () => modal.classList.add('hidden'));
  modal.querySelector('#closePlanDetailBtn')?.addEventListener('click', () => modal.classList.add('hidden'));

  modal.querySelectorAll('.btn-pay-installment').forEach(btn => {
    btn.addEventListener('click', () => {
      const inst = installments.find(i => i.id === btn.dataset.installmentId);
      if (inst) openPayInstallmentModal(plan, inst);
    });
  });
}

function openPayInstallmentModal(plan, installment) {
  if (!canManagePlans()) return;
  const modal = ensurePlanModal();
  const balance = Math.max(0, (parseFloat(installment.amount) || 0) - (parseFloat(installment.paid_amount) || 0));
  const paymentId = newId('pay');

  modal.innerHTML = `
    <div class="modal-body" style="max-width:520px;">
      <div class="modal-head" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
        <div>
          <p class="muted" style="margin:0; font-size:0.85rem;">${plan.patient_name || 'Paciente'} · Cuota #${installment.number}</p>
          <h3 style="margin:2px 0 0;"><i class="fas fa-hand-holding-dollar"></i> Cobrar Cuota</h3>
        </div>
        <button id="closePayInstallment" class="ghost"><i class="fas fa-times"></i></button>
      </div>

      <div style="background:var(--bg-page); border:1px solid var(--border); border-radius:10px; padding:12px; margin-bottom:14px; display:flex; justify-content:space-between;">
        <span class="muted">Saldo de la cuota:</span>
        <strong style="color:var(--danger);">${money(balance)}</strong>
      </div>

      <div class="grid-2" style="gap:12px; margin-bottom:12px;">
        <label class="field">
          <span>Monto a cobrar ($) *</span>
          <input type="number" id="payInstallmentAmount" min="0.01" step="0.01" value="${balance.toFixed(2)}">
        </label>
        <label class="field">
          <span>Medio de pago *</span>
          <select id="payInstallmentMethod">
            <option value="CASH">Efectivo</option>
            <option value="TRANSFER_QR">Transferencia / QR</option>
          </select>
        </label>
      </div>

      <label class="field" style="margin-bottom:12px; display:block;">
        <span>Referencia / Comprobante (obligatoria para transferencia)</span>
        <input type="text" id="payInstallmentReference" placeholder="Ej: CBU/QR o N° de operación">
      </label>

      <label class="field" style="margin-bottom:18px; display:block;">
        <span>Nota</span>
        <input type="text" id="payInstallmentNote" placeholder="Detalle opcional">
      </label>

      <div style="display:flex; justify-content:flex-end; gap:10px;">
        <button id="cancelPayInstallment" class="ghost">Cancelar</button>
        <button id="confirmPayInstallment" class="primary"><i class="fas fa-check"></i> Confirmar Cobro</button>
      </div>
    </div>
  `;

  modal.classList.remove('hidden');
  modal.querySelector('#closePayInstallment')?.addEventListener('click', () => modal.classList.add('hidden'));
  modal.querySelector('#cancelPayInstallment')?.addEventListener('click', () => modal.classList.add('hidden'));

  modal.querySelector('#confirmPayInstallment')?.addEventListener('click', async () => {
    const amount = parseFloat(modal.querySelector('#payInstallmentAmount')?.value);
    const method = modal.querySelector('#payInstallmentMethod')?.value;
    const reference = modal.querySelector('#payInstallmentReference')?.value.trim();
    const note = modal.querySelector('#payInstallmentNote')?.value.trim();

    if (!amount || amount <= 0) {
      showToast('Ingresá un monto válido', 'warning');
      return;
    }
    if (method === 'TRANSFER_QR' && !reference) {
      showToast('La referencia es obligatoria para transferencia / QR', 'warning');
      return;
    }

    const button = modal.querySelector('#confirmPayInstallment');
    if (button) button.disabled = true;

    try {
      const res = await apiFetch(plansEndpoint(), {
        method: 'POST',
        body: JSON.stringify({
          action: 'pay',
          planId: plan.id,
          installmentId: installment.id,
          amount,
          method,
          reference,
          note,
          paymentId
        })
      });
      if (res?.success) {
        showToast(res.message || 'Cuota cobrada correctamente', 'success');
        await loadPaymentPlans();
        const update = plans.find(p => p.id === plan.id);
        if (update) openPlanDetail(update);
        else modal.classList.add('hidden');
        if (typeof window.loadTreasuryData === 'function') window.loadTreasuryData();
      }
    } catch (err) {
      showToast(err.message || 'Error al cobrar la cuota', 'error');
      if (button) button.disabled = false;
    }
  });
}

export function initPaymentPlansModule() {
  if (listenersReady) return;
  listenersReady = true;

  document.addEventListener('click', (event) => {
    const target = event.target.closest?.('#openPlanModalBtn, #refreshPlansBtn, .btn-plan-detail');
    if (!target) return;

    if (target.id === 'openPlanModalBtn') {
      openCreatePlanModal();
      return;
    }
    if (target.id === 'refreshPlansBtn') {
      loadPaymentPlans();
      return;
    }
    if (target.classList.contains('btn-plan-detail')) {
      const plan = plans.find(p => p.id === target.dataset.planId);
      if (plan) openPlanDetail(plan);
    }
  });
}
