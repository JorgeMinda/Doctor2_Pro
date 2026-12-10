/**
 * app-emergency.js - Cita Emergente Express
 * Crea un paciente provisional (registro incompleto) y un turno inmediato.
 */
import { state, api } from './app-state.js';
import { el, apiFetch, showToast } from './app-utils.js';
import { loadProfessionals } from './app-professionals.js';
import { setNav } from './app-navigation.js';
import { selectPatient, loadPatients } from './app-patients.js';

let emDocTouched = false;
let emModalOpen = false;

function userCanEmergency() {
  // Todos los roles autenticados pueden crear citas de emergencia.
  return !!state.user;
}

function todayStr() {
  const d = new Date();
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function nowHHMM() {
  const d = new Date();
  const h = String(d.getHours()).padStart(2, '0');
  const m = String(d.getMinutes()).padStart(2, '0');
  return `${h}:${m}`;
}

function populateDoctorSelect() {
  const sel = el('em-doc');
  if (!sel) return;
  const prev = sel.value;
  sel.innerHTML = '';
  const autoOpt = document.createElement('option');
  autoOpt.value = '';
  autoOpt.textContent = 'Auto-asignar primer médico disponible';
  sel.appendChild(autoOpt);
  (state.professionals || []).forEach(p => {
    const opt = document.createElement('option');
    opt.value = p.id;
    const active = p.active !== 0 && p.active !== false && p.active !== '0';
    opt.textContent = `${p.name}${p.specialty ? ' - ' + p.specialty : ''}${active ? '' : ' (inactivo)'}`;
    if (!active) opt.disabled = true;
    sel.appendChild(opt);
  });
  if (prev && Array.from(sel.options).some(o => o.value === prev)) {
    sel.value = prev;
  }
}

function resolveReceivingDoctor() {
  const user = state.user;
  const profs = state.professionals || [];
  const noticeEl = el('em-notice');
  if (noticeEl) { noticeEl.style.display = 'none'; noticeEl.textContent = ''; }

  if (!user || profs.length === 0) {
    return '';
  }

  const lcUser = String(user.license_code || '').trim();
  const emailUser = String(user.email || '').trim().toLowerCase();

  // Si usuario no tiene license ni email, no hay coincidencia posible -> auto-asignar
  if (!lcUser && !emailUser) {
    return '';
  }

  const matches = profs.filter(p => {
    const lcProf = String(p.license_code || '').trim();
    if (lcUser && lcProf && lcUser === lcProf) return true;
    const emailProf = String(p.email || '').trim().toLowerCase();
    if (emailUser && emailProf && emailUser === emailProf) return true;
    return false;
  });

  const activeMatches = matches.filter(p => p.active !== 0 && p.active !== false && p.active !== '0');

  if (activeMatches.length === 1) {
    return activeMatches[0].id;
  }

  let msg = null;
  if (matches.length === 1 && activeMatches.length === 0) {
    msg = 'El profesional de tu sesión no está disponible; se asignará automáticamente.';
  } else if (matches.length > 1) {
    msg = 'No se pudo determinar un único médico; se asignará automáticamente.';
  }

  if (msg && noticeEl) {
    noticeEl.textContent = msg;
    noticeEl.style.display = 'block';
  }
  return '';
}

function applyReceivingDoctor(force) {
  const sel = el('em-doc');
  if (!sel) return;
  if (!force && emDocTouched) return;
  populateDoctorSelect();
  const resolved = resolveReceivingDoctor();
  if (!emDocTouched) {
    sel.value = resolved;
  }
}

export function openEmergencyModal() {
  if (!userCanEmergency()) {
    showToast('No tenés permisos para crear citas de emergencia', 'error');
    return;
  }
  const modal = el('emergencyModal');
  if (!modal) return;

  emDocTouched = false;
  emModalOpen = true;

  // Reset fields
  if (el('em-firstname')) el('em-firstname').value = '';
  if (el('em-lastname')) el('em-lastname').value = '';
  if (el('em-sex')) el('em-sex').value = '';
  if (el('em-dni')) el('em-dni').value = '';
  if (el('em-age')) el('em-age').value = '';
  if (el('em-phone')) el('em-phone').value = '';
  if (el('em-reason')) el('em-reason').value = 'Atención de emergencia inmediata';
  const noticeEl = el('em-notice');
  if (noticeEl) { noticeEl.style.display = 'none'; noticeEl.textContent = ''; }

  modal.classList.remove('hidden');

  // Ensure professionals loaded
  if (!state.professionals || state.professionals.length === 0) {
    loadProfessionals().then(() => {
      if (emModalOpen && !emDocTouched) {
        applyReceivingDoctor(true);
      }
    }).catch(() => {
      if (el('em-notice')) {
        el('em-notice').textContent = 'No se pudo cargar la lista de médicos; se asignará automáticamente.';
        el('em-notice').style.display = 'block';
      }
    });
  }
  populateDoctorSelect();
  applyReceivingDoctor(true);
}

export function closeEmergencyModal() {
  emModalOpen = false;
  el('emergencyModal')?.classList.add('hidden');
}

async function saveEmergency() {
  if (!userCanEmergency()) {
    showToast('No tenés permisos para crear citas de emergencia', 'error');
    return;
  }
  const firstName = (el('em-firstname')?.value || '').trim();
  const lastName = (el('em-lastname')?.value || '').trim();
  const sex = el('em-sex')?.value || '';
  const dni = (el('em-dni')?.value || '').trim();
  const ageRaw = (el('em-age')?.value || '').trim();
  const phone = (el('em-phone')?.value || '').trim();
  const reason = (el('em-reason')?.value || '').trim() || 'Atención de emergencia inmediata';

  if (!firstName || !lastName || !sex) {
    showToast('Nombre, apellido y sexo son obligatorios', 'error');
    return;
  }

  const age = ageRaw && !isNaN(Number(ageRaw)) ? Number(ageRaw) : null;
  const fullName = `${firstName} ${lastName}`;

  // 1) Crear paciente provisional
  let patient = null;
  try {
    const res = await apiFetch(api.patients, {
      method: 'POST',
      body: JSON.stringify({
        name: fullName,
        sex: sex,
        dni: dni,
        age: age,
        edad_aproximada: age,
        phone: phone,
        registro_incompleto: true,
        notes: 'Paciente provisional creado por Cita Emergente Express'
      })
    });
    patient = res.patient;
  } catch (err) {
    showToast(err.message || 'Error al crear el paciente', 'error');
    return;
  }

  if (!patient || !patient.id) {
    showToast('No se pudo crear el paciente', 'error');
    return;
  }

  // 2) Resolver médico receptor
  const sel = el('em-doc');
  let profId = sel ? sel.value : '';
  if (!profId) {
    const activeProfs = (state.professionals || []).filter(p => p.active !== 0 && p.active !== false && p.active !== '0');
    const pool = activeProfs.length ? activeProfs : (state.professionals || []);
    profId = pool.length ? pool[0].id : '';
  }

  // 3) Crear turno inmediato
  try {
    await apiFetch(api.appointments, {
      method: 'POST',
      body: JSON.stringify({
        patient_id: patient.id,
        patient_name: patient.name || fullName,
        patient_phone: phone,
        professional_id: profId,
        date: todayStr(),
        time: nowHHMM(),
        duration: 30,
        reason: reason,
        status: 'En Atención',
        emergencia: true
      })
    });
  } catch (err) {
    showToast(err.message || 'Error al crear el turno de emergencia', 'error');
    // Patient already created; do not duplicate on retry. User can retry appointment creation manually.
    return;
  }

  showToast('Cita de emergencia creada', 'success');
  closeEmergencyModal();

  // Abrir ficha del paciente
  try {
    setNav('patients');
    await selectPatient(patient.id, 'ficha');
  } catch (e) {
    console.warn('No se pudo abrir la ficha del paciente', e);
  }

  loadPatients();
  if (window.loadAgenda) window.loadAgenda();
}

// Wire late-load of professionals
window.addEventListener('app:professionals-loaded', () => {
  if (emModalOpen && !emDocTouched) {
    applyReceivingDoctor(true);
  }
});

function syncEmergencyButtonsVisibility() {
  const can = userCanEmergency();
  // Botones de emergencia (modal de ambulancia)
  document.querySelectorAll('#emergencyBtn, .emergency-trigger-btn').forEach(btn => {
    btn.style.display = can ? 'inline-flex' : 'none';
  });
  // Botones de cliente de paso (walk-in) - siempre visibles para usuarios autenticados
  document.querySelectorAll('#agendaEmergencyBtn, #quickWalkInBtn').forEach(btn => {
    btn.style.display = can ? 'inline-flex' : 'none';
  });
}

document.addEventListener('DOMContentLoaded', () => {
  // Toggle button visibility by role & wire click on all emergency triggers
  // Show/hide immediately (may be hidden if no role loaded yet)
  syncEmergencyButtonsVisibility();
  
  // Botones de emergencia (modal de ambulancia)
  document.querySelectorAll('#emergencyBtn, .emergency-trigger-btn').forEach(btn => {
    if (!btn.dataset.hasEmergencyListener) {
      btn.dataset.hasEmergencyListener = 'true';
      btn.addEventListener('click', openEmergencyModal);
    }
  });
  
  // Botones de cliente de paso (walk-in)
  document.querySelectorAll('#agendaEmergencyBtn, #quickWalkInBtn').forEach(btn => {
    if (!btn.dataset.hasWalkInListener) {
      btn.dataset.hasWalkInListener = 'true';
      btn.addEventListener('click', openWalkInModal);
    }
  });
  
  el('closeEmergencyModal')?.addEventListener('click', closeEmergencyModal);
  el('cancelEmergencyModal')?.addEventListener('click', closeEmergencyModal);
  el('saveEmergencyBtn')?.addEventListener('click', saveEmergency);

  // Escape to close
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && emModalOpen) {
      closeEmergencyModal();
    }
  });

  // Re-evaluate visibility when session becomes available (role loaded)
  window.addEventListener('app:authenticated', syncEmergencyButtonsVisibility);
});

// expose
window.openEmergencyModal = openEmergencyModal;
window.closeEmergencyModal = closeEmergencyModal;

/**
 * Modal rápido para Clientes de Paso (Walk-in)
 * Crea un turno inmediato con opción de cobro directo
 */
async function openWalkInModal() {
  // Confirmar acción
  const shouldProceed = confirm('¿Crear turno de cliente de paso?\n\nEsto crea un paciente provisional y un turno inmediato. Podés completar el pago al finalizar la cita.');
  if (!shouldProceed) return;

  // Preguntar por pago inmediato
  const shouldPayNow = confirm('¿Cobrar ahora?\n\n- Sí: Registrar cobro inmediatamente (efectivo o transferencia)\n- No: Finalizar cita con saldo pendiente');
  
  if (shouldPayNow) {
    // Abrir modal de pago directo
    const walkInPatientName = prompt('Nombre del cliente:', '');
    if (!walkInPatientName) return;
    
    const costStr = prompt('Costo de la consulta:', '0');
    const cost = parseFloat(costStr) || 0;
    
    const method = confirm('Cobrar en efectivo?') ? 'Efectivo' : 'Transferencia';
    const reference = method === 'Transferencia' ? prompt('Referencia (CBU/Nro operación):', '') : '';
    
    // Crear paciente provisional
    let walkInPatientId;
    try {
      const patientRes = await apiFetch(api.patients, {
        method: 'POST',
        body: JSON.stringify({
          name: walkInPatientName,
          hcNumber: 'WP-' + Date.now().toString().slice(-6),
          registro_incompleto: true,
          phone: ''
        })
      });
      walkInPatientId = patientRes.patient?.id || patientRes.id;
    } catch (e) {
      showToast('Error al crear paciente provisional', 'error');
      return;
    }
    
    // Crear turno con cobro inmediato
    try {
      await apiFetch(api.appointments, {
        method: 'POST',
        body: JSON.stringify({
          patientId: walkInPatientId,
          professional_id: state.selectedProfessional || (state.professionals || [])[0]?.id,
          date: todayStr(),
          time: nowHHMM(),
          reason: 'Cliente de paso',
          status: 'Atendido',
          cost: cost,
          emergencia: true
        })
      });
      
      // Registrar ingreso en tesorería
      const paymentId = `pay_${Date.now()}`;
      await apiFetch(api.treasury, {
        method: 'POST',
        body: JSON.stringify({
          type: 'INCOME',
          amount: cost,
          concept: `Cobro cliente de paso (${walkInPatientName})`,
          personName: walkInPatientName,
          paymentMethod: method === 'Efectivo' ? 'CASH' : 'TRANSFER_QR',
          reference: reference,
          referenceId: 'pay_' + paymentId,
          patientId: walkInPatientId,
          receiptNumber: 'REC-' + new Date().toISOString().slice(0,10).replace(/-/g,'') + '-' + paymentId.slice(-4)
        })
      });
      
      showToast(`${cost > 0 ? 'Cobro registrado: $' + cost.toLocaleString('es-AR') : 'Cliente atendido sin cobro'}`, 'success');
    } catch (e) {
      showToast('Error al crear el turno', 'error');
    }
  } else {
    // Sin pago inmediato - solo crear turno pendiente
    const walkInPatientName = prompt('Nombre del cliente:', '');
    if (!walkInPatientName) return;
    
    try {
      const patientRes = await apiFetch(api.patients, {
        method: 'POST',
        body: JSON.stringify({
          name: walkInPatientName,
          hcNumber: 'WP-' + Date.now().toString().slice(-6),
          registro_incompleto: true,
          phone: ''
        })
      });
      const patientId = patientRes.patient?.id || patientRes.id;
      
      await apiFetch(api.appointments, {
        method: 'POST',
        body: JSON.stringify({
          patientId: patientId,
          professional_id: state.selectedProfessional || (state.professionals || [])[0]?.id,
          date: todayStr(),
          time: nowHHMM(),
          reason: 'Cliente de paso',
          status: 'Pendiente',
          cost: 0,
          emergencia: true
        })
      });
      
      showToast('Turno creado. El cliente podrá finalizar con pago después.', 'success');
    } catch (e) {
      showToast('Error al crear el turno', 'error');
    }
  }
}

// Exportar para uso global
window.openWalkInModal = openWalkInModal;
