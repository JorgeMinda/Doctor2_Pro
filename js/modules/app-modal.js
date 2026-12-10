/**
 * app-modal.js - Modales de Turnos, Perfil, Apariencia y Ajustes
 */
import { state, api } from './app-state.js';
import { el, formatDate, apiFetch, showToast, resolvePatientPhone } from './app-utils.js';
import { loadMonth } from './app-calendar.js';
import { showConfirmDialog } from './app-dialog.js';
import { checkIsTimeBlocked, describeBlock, showBlockedNotificationToast } from './app-block-alert.js';

let editingAppointmentId = null;
let completingAppointmentId = null; // Para modo completar consulta
let completionPaymentId = null; // Id estable por apertura del modal (anti doble clic)
let appointmentSaving = false; // Evita envíos duplicados mientras se guarda

const STATUS_OPTIONS = ['Reservado', 'Confirmado', 'Reprogramado', 'En curso', 'En Atención', 'Atendido', 'Ausente', 'Cancelado'];

/** Normaliza el estado crudo (EN/ES) a una opción válida del select #formStatus */
function normalizeStatusValue(status) {
  const s = String(status || '').toLowerCase().trim();
  const map = {
    scheduled: 'Reservado', reservado: 'Reservado',
    confirmed: 'Confirmado', confirmado: 'Confirmado',
    'en curso': 'En curso', in_progress: 'En curso', 'in-progress': 'En curso',
    'en atención': 'En Atención', 'en atencion': 'En Atención', 'en-atencion': 'En Atención',
    cancelled: 'Cancelado', cancelado: 'Cancelado',
    completed: 'Atendido', atendido: 'Atendido', done: 'Atendido',
    rescheduled: 'Reprogramado', reprogramado: 'Reprogramado',
    absent: 'Ausente', ausente: 'Ausente',
    eliminado: 'Eliminado', deleted: 'Eliminado'
  };
  if (map[s]) return map[s];
  return STATUS_OPTIONS.includes(status) ? status : 'Reservado';
}

export function openModal(opts = {}) {
  const modal = el('modal');
  if (!modal) return;

  editingAppointmentId = opts.appointment ? opts.appointment.id : null;
  completingAppointmentId = opts.completing ? opts.appointment.id : null;
  const paymentRandom = (typeof crypto !== 'undefined' && crypto.randomUUID)
    ? crypto.randomUUID().replace(/-/g, '')
    : `${Date.now()}${Math.random().toString(16).slice(2)}`;
  completionPaymentId = opts.completing ? `pay_${paymentRandom}` : null;

  const formProf = el('formProfessional');
  const formDate = el('formDate');
  const formTime = el('formTime');
  const formDuration = el('formDuration');
  const formReason = el('formReason');
  const formPatient = el('formPatient');
  const formPhone = el('formPhone');
  const formEmail = el('formEmail');
  const formObs = el('formObs');
  const formCost = el('formCost');
  const modalTitle = el('modalTitle');
  const saveBtn = el('saveApt') || el('saveAppointment');
  const deleteBtn = el('deleteAptBtn');
  const cancelBtn = el('cancelAptBtn');

  const now = new Date();
  const todayStr = formatDate(now);

  // Mostrar/ocultar campos de completación según el modo
  const completionFields = el('completionFields');
  const completionCostField = el('completionCostField');
  const completionPaymentFields = el('completionPaymentFields');
  const completionReferenceField = el('completionReferenceField');
  const completionBalancePreview = el('completionBalancePreview');
  const slotsCard = el('slotsCardWrapper');
  if (completingAppointmentId) {
    if (completionFields) completionFields.style.display = 'flex';
    if (completionCostField) completionCostField.style.display = 'flex';
    if (completionPaymentFields) completionPaymentFields.style.display = 'flex';
    if (completionReferenceField) completionReferenceField.style.display = 'flex';
    if (completionBalancePreview) completionBalancePreview.style.display = 'block';
    if (slotsCard) slotsCard.style.display = 'none';
    if (modalTitle) modalTitle.innerHTML = `<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-calendar-check text-primary"><path d="M8 2v4"></path><path d="M16 2v4"></path><rect width="18" height="18" x="3" y="4" rx="2"></rect><path d="M3 10h18"></path><path d="m9 16 2 2 4-4"></path></svg> <span>Completar atención</span>`;
    if (saveBtn) saveBtn.innerHTML = 'Completar atención';
  } else {
    if (completionFields) completionFields.style.display = 'none';
    if (completionCostField) completionCostField.style.display = 'none';
    if (completionPaymentFields) completionPaymentFields.style.display = 'none';
    if (completionReferenceField) completionReferenceField.style.display = 'none';
    if (completionBalancePreview) completionBalancePreview.style.display = 'none';
    if (slotsCard) slotsCard.style.display = '';
  }

  if (formDate) {
    if (opts.appointment) {
      const a = opts.appointment;
      formDate.value = a.date || '';
      if (formProf) formProf.value = a.professional_id || '';
      // Si la cita histórica es del pasado, permitimos ver su fecha pero establecemos min al menor entre a.date y todayStr
      formDate.min = (a.date && a.date < todayStr) ? a.date : todayStr;
      formDate.style.borderColor = '';
      if (formDuration) formDuration.value = String(a.duration || 30);
      if (formReason) formReason.value = a.reason || '';
      if (formPatient) formPatient.value = a.patient_name || '';
      if (formPhone) formPhone.value = a.patient_phone || '';
      if (formObs) formObs.value = a.observation || '';
      if (formCost) formCost.value = a.cost || '';

      // Actualizar patientId en el dataset del modal para completar atención
      if (modal && a.patient_id) modal.dataset.patientId = a.patient_id;

      if (completingAppointmentId) {
        const paidBefore = (Array.isArray(a.payments) ? a.payments : [])
          .reduce((sum, p) => sum + (parseFloat(p.amount) || 0), 0);
        const balance = Math.max(0, (parseFloat(a.cost) || 0) - paidBefore);
        const paidInput = el('formPaidAmount');
        const methodSelect = el('formPaymentMethod');
        const referenceInput = el('formPaymentReference');
        // No se precarga el monto: solo se registra un ingreso si el usuario
        // escribe explícitamente lo que realmente cobró.
        if (paidInput) paidInput.value = '';
        if (methodSelect) methodSelect.value = 'CASH';
        if (referenceInput) referenceInput.value = '';

        const updateCompletionPreview = () => {
          const cost = parseFloat(el('formCost')?.value) || 0;
          const paid = parseFloat(el('formPaidAmount')?.value) || 0;
          const remaining = Math.max(0, cost - paidBefore - paid);
          const amountEl = el('completionBalanceAmount');
          if (amountEl) {
            amountEl.textContent = `$${remaining.toLocaleString('es-AR', { minimumFractionDigits: 2 })}`;
            amountEl.style.color = remaining > 0.005 ? 'var(--danger)' : 'var(--success)';
          }
          const referenceField = el('completionReferenceField');
          if (referenceField) {
            referenceField.style.display = el('formPaymentMethod')?.value === 'TRANSFER_QR' ? 'flex' : 'none';
          }
        };

        if (el('formPaidAmount')) el('formPaidAmount').addEventListener('input', updateCompletionPreview);
        if (el('formPaymentMethod')) el('formPaymentMethod').addEventListener('change', updateCompletionPreview);
        updateCompletionPreview();
      }

      // Autocompletar email: primero el de la cita, o buscar en la ficha del paciente
      if (formEmail) {
        formEmail.value = a.patient_email || '';
        if (!formEmail.value && (a.patient_id || a.patient_name) && Array.isArray(state.patients)) {
          const found = state.patients.find(p => p.id === a.patient_id || (p.name && p.name.trim().toLowerCase() === a.patient_name.trim().toLowerCase()));
          if (found && found.email) {
            formEmail.value = found.email;
          }
        }
      }

      // Configurar botones de Eliminar y Cancelar en modo edición
      if (deleteBtn) {
        deleteBtn.style.display = 'inline-flex';
      }
      if (cancelBtn) {
        cancelBtn.style.display = 'inline-flex';
        const isCancelled = a.status === 'Cancelado' || a.status === 'cancelled' || String(a.status || '').toLowerCase().includes('cancel');
        if (isCancelled) {
          cancelBtn.innerHTML = '<i class="fas fa-redo"></i> Reactivar Cita';
          cancelBtn.style.color = 'var(--primary)';
          cancelBtn.style.borderColor = 'rgba(99,102,241,0.35)';
          cancelBtn.title = 'Reactivar esta cita en la agenda';
        } else {
          cancelBtn.innerHTML = '<i class="fas fa-ban"></i> Cancelar Cita';
          cancelBtn.style.color = '#d97706';
          cancelBtn.style.borderColor = 'rgba(217,119,6,0.35)';
          cancelBtn.title = 'Marcar cita como cancelada (libera el horario)';
        }
      }

      if (saveBtn) {
        saveBtn.innerHTML = 'Confirmar';
      }

      loadSlots(a.date, a.time);
    } else {
      // Nueva cita: establecer min a hoy
      formDate.min = todayStr;
    }
  } else {
    // Modo Nuevo Turno
    let targetDate = opts.date || formatDate(state.selectedDate);
    if (targetDate < todayStr) {
      targetDate = todayStr;
    }
    if (formDate) {
      formDate.value = targetDate;
      formDate.min = todayStr;
      formDate.style.borderColor = '';
    }
    if (formDuration) formDuration.value = '30';
    if (formReason) formReason.value = '';
    if (formObs) formObs.value = '';
    if (formCost) formCost.value = '';

    // Ocultar botones de eliminar/cancelar para citas nuevas
    if (deleteBtn) deleteBtn.style.display = 'none';
    if (cancelBtn) cancelBtn.style.display = 'none';
    if (saveBtn) saveBtn.innerHTML = 'Confirmar';

    // Resolver paciente si viene por ID o nombre
    let foundPatient = null;
    if (opts.patientId && Array.isArray(state.patients)) {
      foundPatient = state.patients.find(p => p.id === opts.patientId);
    } else if (opts.patientName && Array.isArray(state.patients)) {
      foundPatient = state.patients.find(p => p.name && p.name.trim().toLowerCase() === opts.patientName.trim().toLowerCase());
    }

    if (foundPatient) {
      if (formPatient) formPatient.value = foundPatient.name;
    if (formPhone) formPhone.value = foundPatient.phone || opts.patientPhone || '';
    if (formEmail) formEmail.value = foundPatient.email || '';
    if (formObs) formObs.value = foundPatient.notes || '';
    if (formCost) formCost.value = '';
      if (formProf && foundPatient.assignedProfessionalId) formProf.value = foundPatient.assignedProfessionalId;
      if (modal) modal.dataset.patientId = foundPatient.id;
    } else {
      if (formPatient) formPatient.value = opts.patientName || '';
    if (formPhone) formPhone.value = opts.patientPhone || '';
    if (formEmail) formEmail.value = opts.patientEmail || '';
    if (formObs) formObs.value = '';
    if (formCost) formCost.value = '';
      if (opts.patientId && modal) modal.dataset.patientId = opts.patientId;
    }

    loadSlots(targetDate, opts.time || null);

    const targetMonth = (targetDate || '').substring(0, 7);
    if (targetMonth && !(state.appointments || []).some(a => (a.date || '').startsWith(targetMonth))) {
      apiFetch(`${api.appointments}?month=${targetMonth}`).then(data => {
        if (Array.isArray(data?.appointments) && data.appointments.length > 0) {
          const map = new Map((state.appointments || []).map(a => [a.id, a]));
          data.appointments.forEach(a => map.set(a.id, a));
          state.appointments = Array.from(map.values());
          loadSlots(targetDate, opts.time || null);
        }
      }).catch(() => {});
    }
  }

  // Escuchadores de eventos para actualizar horarios reactivamente
  if (formDate && !formDate.dataset.hasSlotListener) {
    formDate.dataset.hasSlotListener = 'true';
    let pendingDateValidation = null;
    
    const validateDateNotPassed = () => {
      const nowNow = new Date();
      const currentToday = formatDate(nowNow);
      const val = formDate.value;

      if (!editingAppointmentId) {
        if (val && val < currentToday) {
          showToast('⚠️ No es posible seleccionar fechas pasadas. Seleccioná hoy o una fecha posterior.', 'warning');
          formDate.value = currentToday;
          formDate.style.borderColor = 'var(--danger)';
          setTimeout(() => { if (formDate) formDate.style.borderColor = ''; }, 2500);
          return true;
        }
      } else {
        const origApt = state.appointments?.find(a => a.id === editingAppointmentId);
        const origDate = origApt?.date || currentToday;
        if (val && val < currentToday && val !== origDate) {
          showToast('⚠️ No es posible reprogramar un turno a una fecha pasada.', 'warning');
          formDate.value = origDate >= currentToday ? origDate : currentToday;
          formDate.style.borderColor = 'var(--danger)';
          setTimeout(() => { if (formDate) formDate.style.borderColor = ''; }, 2500);
          return true;
        }
      }
      return false;
    };

    const onDateInput = () => {
      // Resetear scheduled validation y validar inmediatamente
      if (pendingDateValidation) clearTimeout(pendingDateValidation);
      validateDateNotPassed();
    };

    const onDateChange = () => {
      // Validación final al perder foco
      validateDateNotPassed();
      loadSlots(formDate.value, formTime ? formTime.value : null);

      // Si la fecha pertenece a un mes no cargado en memoria, traerlo en segundo plano y refrescar slots
      const val = formDate.value;
      const targetMonth = (val || '').substring(0, 7);
      if (targetMonth && !(state.appointments || []).some(a => (a.date || '').startsWith(targetMonth))) {
        apiFetch(`${api.appointments}?month=${targetMonth}`).then(data => {
          if (Array.isArray(data?.appointments) && data.appointments.length > 0) {
            const map = new Map((state.appointments || []).map(a => [a.id, a]));
            data.appointments.forEach(a => map.set(a.id, a));
            state.appointments = Array.from(map.values());
            loadSlots(formDate.value, formTime ? formTime.value : null);
          }
        }).catch(() => {});
      }
    };

    formDate.addEventListener('change', onDateChange);
    formDate.addEventListener('input', onDateInput);
  }
  if (formProf && !formProf.dataset.hasSlotListener) {
    formProf.dataset.hasSlotListener = 'true';
    formProf.addEventListener('change', () => loadSlots(formDate ? formDate.value : null, formTime ? formTime.value : null));
  }
  if (formDuration && !formDuration.dataset.hasSlotListener) {
    formDuration.dataset.hasSlotListener = 'true';
    formDuration.addEventListener('change', () => loadSlots(formDate ? formDate.value : null, formTime ? formTime.value : null));
  }

  // Botones de acción cancelar / eliminar
  if (deleteBtn && !deleteBtn.dataset.hasListener) {
    deleteBtn.dataset.hasListener = 'true';
    deleteBtn.addEventListener('click', deleteAppointment);
  }
  if (cancelBtn && !cancelBtn.dataset.hasListener) {
    cancelBtn.dataset.hasListener = 'true';
    cancelBtn.addEventListener('click', toggleCancelAppointment);
  }

  // Inicializar autocompletado de pacientes
  setupPatientAutocomplete();

  modal.classList.remove('hidden');
}

export function closeModal() {
  const modal = el('modal');
  if (modal) {
    modal.classList.add('hidden');
    delete modal.dataset.patientId;
  }
  // Resetear completingAppointmentId al cerrar
  completingAppointmentId = null;
  completionPaymentId = null;
}

/**
 * Autocompletado inteligente de pacientes en el formulario de turnos.
 * Usa un atributo data en el input como guardia para no duplicar listeners,
 * pero re-oculta el dropdown y limpia el estado cada vez que se abre el modal.
 */
function setupPatientAutocomplete() {
  const input = el('formPatient');
  const dropdown = el('patientAutocompleteDropdown');
  if (!input || !dropdown) return;

  // Siempre cerrar el dropdown al (re)abrir el modal
  dropdown.classList.add('hidden');
  dropdown.innerHTML = '';

  // Si ya tiene listeners configurados, no duplicar - solo reset UI
  if (input.dataset.autocomplete === 'true') return;
  input.dataset.autocomplete = 'true';

  function renderDropdown(filterText = '') {
    const q = filterText.toLowerCase().trim();
    const matches = (state.patients || []).filter(p => {
      if (!q) return true;
      return (
        (p.name && p.name.toLowerCase().includes(q)) ||
        (p.dni && p.dni.toString().includes(q)) ||
        (p.phone && p.phone.includes(q)) ||
        (p.email && p.email.toLowerCase().includes(q))
      );
    }).slice(0, 8);

    if (matches.length === 0) {
      dropdown.innerHTML = '<div class="patient-autocomplete-item" style="color:var(--muted); cursor:default;">No se encontraron pacientes existentes. Podés escribir uno nuevo.</div>';
      dropdown.classList.remove('hidden');
      return;
    }

    dropdown.innerHTML = matches.map(p => `
      <div class="patient-autocomplete-item" data-id="${p.id}">
        <div class="pat-info">
          <div class="pat-name"><i class="fas fa-user-circle" style="color:var(--primary);"></i> ${p.name}</div>
          <div class="pat-meta">
            ${p.dni ? `<span>Cédula: ${p.dni}</span>` : ''} 
            ${p.phone ? `<span>. 📱 ${p.phone}</span>` : ''}
            ${p.email ? `<span>. ✉️ ${p.email}</span>` : ''}
            ${p.insurance ? `<span>. 🏥 ${p.insurance}</span>` : ''}
          </div>
        </div>
        <span class="pat-badge">Seleccionar</span>
      </div>
    `).join('');

    dropdown.classList.remove('hidden');
  }

  function selectPatient(patient) {
    input.value = patient.name;
    const formPhone = el('formPhone');
    const formEmail = el('formEmail');
    const formProf = el('formProfessional');
    const modal = el('modal');

    if (formPhone && patient.phone) formPhone.value = patient.phone;
    if (formEmail && patient.email) formEmail.value = patient.email;
    if (formProf && patient.assignedProfessionalId) {
      formProf.value = patient.assignedProfessionalId;
    }
    if (modal) modal.dataset.patientId = patient.id;

    dropdown.classList.add('hidden');
    showToast(`Paciente "${patient.name}" autocompletado`, 'info');

    // Recalcular horarios disponibles del profesional seleccionado
    loadSlots();
  }

  input.addEventListener('input', () => renderDropdown(input.value));
  input.addEventListener('focus', () => renderDropdown(input.value));

  // Autocompletado si escribe el nombre completo exacto y sale del input
  input.addEventListener('blur', () => {
    setTimeout(() => {
      const val = input.value.trim().toLowerCase();
      if (!val || !Array.isArray(state.patients)) return;
      const exactMatch = state.patients.find(p => p.name && p.name.trim().toLowerCase() === val);
      if (exactMatch) {
        selectPatient(exactMatch);
      }
    }, 200);
  });

  // Delegación de eventos en el contenedor del dropdown (evita duplicar listeners por ítem)
  dropdown.addEventListener('click', (e) => {
    const item = e.target.closest('.patient-autocomplete-item[data-id]');
    if (!item) return;
    const patId = item.dataset.id;
    const patient = (state.patients || []).find(p => p.id === patId);
    if (patient) selectPatient(patient);
  });

  // Cerrar al hacer clic afuera
  document.addEventListener('click', (e) => {
    if (!input.contains(e.target) && !dropdown.contains(e.target)) {
      dropdown.classList.add('hidden');
    }
  });
}


/**
 * Carga y renderiza la cuadrícula interactiva de horarios del día (Estilo Radix / Tailwind)
 * Valida horarios disponibles, ocupados y pasados en tiempo real.
 */
export function loadSlots(selectedDate = null, explicitTime = null) {
  const container = el('slotsGridContainer');
  const select = el('formTime');
  const profSelect = el('formProfessional');
  const dateInput = el('formDate');
  const freeCountEl = el('slotsFreeCount');
  const selectedBadge = el('selectedTimeBadge');
  const saveBtn = el('saveApt') || el('saveAppointment');

  const now = new Date();
  const todayStr = formatDate(now);
  const targetDate = selectedDate || dateInput?.value || todayStr;
  const isPastDate = targetDate < todayStr;
  const isToday = targetDate === todayStr;
  const currentMinutesNow = now.getHours() * 60 + now.getMinutes();
  const profId = profSelect?.value || '';

  // Duración activa de la cita (segmented control de duración)
  const durEl = el('formDuration');
  const duration = durEl ? parseInt(durEl.value) || 30 : 30;

  if (!container && !select) return;

  let currentTime = explicitTime || select?.value || '';

  // VALIDACIÓN ESTRICTA: Fecha pasada en nuevo agendamiento
  if (!editingAppointmentId && isPastDate) {
    if (container) {
      container.innerHTML = `
        <div style="grid-column: 1 / -1; padding: 20px 14px; text-align: center; color: #dc2626; font-size: 0.88rem; background: rgba(239,68,68,0.06); border-radius: 10px; border: 1.5px dashed rgba(239,68,68,0.35);">
          <i class="fas fa-calendar-times" style="font-size: 1.6rem; margin-bottom: 6px; display: block; color: #dc2626;"></i>
          <strong>Fecha no disponible:</strong> La fecha seleccionada (${targetDate}) ya ha transcurrido.
          <div style="margin-top: 4px; font-size: 0.8rem; color: var(--muted);">Por favor elegí la fecha de hoy o una fecha posterior para agendar turnos.</div>
          <button type="button" class="btn primary" style="margin-top: 10px; font-size: 0.78rem; padding: 5px 14px; cursor: pointer;" id="btnGoToday">
            <i class="fas fa-calendar-day"></i> Ir a Fecha de Hoy
          </button>
        </div>
      `;
      const btnGoToday = container.querySelector('#btnGoToday');
      if (btnGoToday) {
        btnGoToday.addEventListener('click', () => {
          if (dateInput) {
            dateInput.value = todayStr;
            dateInput.dispatchEvent(new Event('change'));
          } else {
            loadSlots(todayStr);
          }
        });
      }
    }
    if (select) {
      select.innerHTML = '<option value="">(Fecha Pasada - No disponible)</option>';
      select.value = '';
    }
    if (freeCountEl) freeCountEl.textContent = '0 horas libres (Fecha pasada)';
    if (selectedBadge) selectedBadge.style.display = 'none';
    if (saveBtn) saveBtn.disabled = true;
    return;
  }

  // 1. Verificar si la fecha está bloqueada por emergencia o feriado
  const dayBlocks = (state.blockedDays || []).filter(b => {
    const from = b.date_from || b.date;
    const to = b.date_to || from;
    const inRange = targetDate >= from && targetDate <= to;
    if (!inRange) return false;
    return b.professional_id === 'all' || b.professional_id === profId;
  });

  const fullDayBlock = dayBlocks.find(b => b.all_day !== false && (!b.time_from || !b.time_to));
  if (fullDayBlock) {
    if (container) {
      container.innerHTML = `
        <div style="grid-column: 1 / -1; padding: 20px 14px; text-align: center; color: var(--danger); font-size: 0.88rem; background: rgba(239,68,68,0.06); border-radius: 8px; border: 1px dashed rgba(239,68,68,0.3);">
          <i class="fas fa-ban" style="font-size: 1.4rem; margin-bottom: 6px; display: block;"></i>
          <strong>Fecha no disponible:</strong> Bloqueada por "${fullDayBlock.reason}" (${fullDayBlock.professional_name || 'Todo el consultorio'})
        </div>
      `;
    }
    if (select) select.innerHTML = '<option value="">(Fecha Bloqueada - Día Completo)</option>';
    if (freeCountEl) freeCountEl.textContent = '0 horas libres (Día bloqueado)';
    if (selectedBadge) selectedBadge.style.display = 'none';
    if (saveBtn) saveBtn.disabled = true;
    return;
  }

  if (saveBtn) saveBtn.disabled = false;

  // 2. Obtener citas existentes para esta fecha y profesional (excluyendo canceladas y la cita en edición)
  const existingApts = (state.appointments || []).filter(a => {
    if (a.date !== targetDate) return false;
    const isAptCancelled = a.status === 'Cancelado' || a.status === 'cancelled' || String(a.status || '').toLowerCase().includes('cancel');
    if (isAptCancelled) return false; // Citas canceladas dejan el horario libre
    if (editingAppointmentId && a.id === editingAppointmentId) return false; // La cita propia no se auto-bloquea
    if (profId && a.professional_id && a.professional_id !== profId) return false; // Es de otro profesional
    return true;
  });

  // Generar lista de horarios desde 00:00 hasta 23:30 (cada 30 min) - atención 24 horas
  const times = [];
  for (let h = 0; h <= 23; h++) {
    const hh = String(h).padStart(2, '0');
    times.push(`${hh}:00`);
    times.push(`${hh}:30`);
  }

  let freeSlotsCount = 0;
  const slotDataList = [];

  for (const t of times) {
    const [h, m] = t.split(':').map(Number);
    const slotMin = h * 60 + m;

    // Verificar bloqueo horario específico por emergencia/feriado
    const hourBlock = dayBlocks.find(b => !b.all_day && b.time_from && b.time_to && t >= b.time_from && t <= b.time_to);

    // Verificar si alguna cita existente ocupa este minuto del día según su hora de inicio y duración
    const occupyingApt = existingApts.find(a => {
      const aDur = parseInt(a.duration) || 30;
      const [aH, aM] = (a.time || '00:00').split(':').map(Number);
      const aStart = aH * 60 + aM;
      const aEnd = aStart + aDur;
      return (slotMin >= aStart && slotMin < aEnd);
    });

    const isPast = isPastDate || (isToday && (slotMin < currentMinutesNow));

    let status = 'available';
    let occupantName = '';

    if (hourBlock) {
      status = 'occupied';
      occupantName = `Bloqueo: ${hourBlock.reason}`;
    } else if (occupyingApt) {
      status = 'occupied';
      occupantName = `Cita: ${occupyingApt.patient_name || 'Paciente'}`;
    } else if (isPast) {
      if (editingAppointmentId && currentTime === t) {
        status = 'selected';
      } else {
        status = 'past';
      }
    } else if (currentTime === t) {
      status = 'selected';
      freeSlotsCount++;
    } else {
      status = 'available';
      freeSlotsCount++;
    }

    slotDataList.push({ time: t, status, occupantName, isSelected: status === 'selected' });
  }

  // Si no hay horario actual seleccionado o el seleccionado ya no es válido (ocupado o pasado en cita nueva):
  const currentSlotObj = slotDataList.find(s => s.time === currentTime);
  const isCurrentInvalid = !currentSlotObj || currentSlotObj.status === 'occupied' || (!editingAppointmentId && currentSlotObj.status === 'past');

  if (!currentTime || isCurrentInvalid) {
    const firstFree = slotDataList.find(s => s.status === 'available');
    if (firstFree) {
      currentTime = firstFree.time;
      firstFree.status = 'selected';
      firstFree.isSelected = true;
    } else {
      currentTime = '';
    }
  }

  // Rango contiguo que abarca la cita según la duración elegida [inicio, fin)
  let rangeStartMin = null;
  let rangeEndMin = null;
  let rangeConflict = false;

  const toMinutes = (t) => {
    const [hh, mm] = (t || '00:00').split(':').map(Number);
    return hh * 60 + mm;
  };
  const toTimeStr = (total) => {
    const eh = Math.floor(total / 60) % 24;
    const em = total % 60;
    return `${String(eh).padStart(2, '0')}:${String(em).padStart(2, '0')}`;
  };

  if (currentTime) {
    rangeStartMin = toMinutes(currentTime);
    rangeEndMin = rangeStartMin + duration;
    slotDataList.forEach(s => {
      const sMin = toMinutes(s.time);
      if (sMin <= rangeStartMin || sMin >= rangeEndMin) return;
      if (s.status === 'available') {
        s.inRange = true; // Bloque intermedio del rango (marcado visualmente)
      } else if (s.status === 'occupied') {
        rangeConflict = true; // El rango choca con una cita u horario bloqueado
      }
    });
  }

  // Si el rango elegido choca con otro horario ocupado, no permitir guardar
  if (saveBtn && rangeConflict) saveBtn.disabled = true;

  // Actualizar contador superior (formato horarios libres, ej: "24 horarios libres")
  if (freeCountEl) {
    if (freeSlotsCount === 0) {
      freeCountEl.textContent = isToday ? '0 horarios libres (ocupados o transcurridos)' : '0 horarios libres';
    } else {
      freeCountEl.textContent = `${freeSlotsCount} horario${freeSlotsCount === 1 ? '' : 's'} libre${freeSlotsCount === 1 ? '' : 's'}`;
    }
  }

  // Sincronizar select nativo oculto
  if (select) {
    select.innerHTML = times.map(t => {
      const slot = slotDataList.find(s => s.time === t);
      const disabledAttr = (slot && (slot.status === 'occupied' || (!editingAppointmentId && slot.status === 'past'))) ? 'disabled' : '';
      return `<option value="${t}" ${disabledAttr} ${t === currentTime ? 'selected' : ''}>${t} hs</option>`;
    }).join('');
    select.value = currentTime;
  }

  // Actualizar badge con el rango horario seleccionado (inicio - fin según duración)
  if (selectedBadge) {
    if (currentTime && rangeEndMin !== null) {
      selectedBadge.textContent = `${currentTime} - ${toTimeStr(rangeEndMin)} hs`;
      selectedBadge.style.display = 'inline-flex';
      selectedBadge.classList.toggle('range-conflict', rangeConflict);
    } else {
      selectedBadge.style.display = 'none';
      selectedBadge.classList.remove('range-conflict');
    }
  }

  // Si es cita nueva y no quedan turnos disponibles en el día, deshabilitar botón de guardar
  if (!editingAppointmentId && freeSlotsCount === 0 && !currentTime) {
    if (saveBtn) saveBtn.disabled = true;
  }

  // Renderizar los chips interactivos en el contenedor (panel "Horarios del día", grilla plana)
  if (container) {
    // Función para calcular hora de fin
    const endTimeStr = (startTime) => {
      const [h, m] = startTime.split(':').map(Number);
      const total = h * 60 + m + duration;
      const eh = Math.floor(total / 60) % 24;
      const em = total % 60;
      return `${String(eh).padStart(2, '0')}:${String(em).padStart(2, '0')}`;
    };

    // Chips estilo panel "Horarios del día": grilla plana con borde 2px neón (teal/rose/gris)
    const clockIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-3.5 shrink-0" aria-hidden="true"><path d="M12 6v6l4 2"></path><circle cx="12" cy="12" r="10"></circle></svg>';
    const checkIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-3.5 shrink-0" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>';

    const chipsHtml = slotDataList.map(s => {
      if (s.status === 'occupied') {
        return `
          <button type="button" disabled aria-disabled="true" data-status="occupied" title="${s.occupantName}" class="slot-chip-btn slot-occupied flex flex-col items-center justify-center rounded-lg border-2 border-rose-500/70 bg-rose-950/30 py-2 px-1.5 text-[13px] font-mono font-semibold leading-none text-rose-300 cursor-not-allowed select-none">
            <span class="flex items-center gap-1.5"><span class="slot-occupied-dot inline-block size-1.5 rounded-full bg-rose-400 shrink-0"></span><span class="slot-occupied-time line-through">${s.time}</span></span>
            <span class="slot-occupied-text text-[10px] font-sans font-medium line-through text-rose-400/80 mt-1">Ocupado</span>
          </button>
        `;
      }
      if (s.status === 'past') {
        return `
          <button type="button" disabled data-status="past" title="Horario ya transcurrido en el día de hoy" class="slot-chip-btn slot-past flex flex-col items-center justify-center rounded-lg border-2 border-white/10 bg-white/[0.03] py-2 px-1.5 text-[13px] font-mono font-semibold leading-none text-white/30 cursor-not-allowed select-none opacity-70">
            <span class="flex items-center gap-1.5">${clockIcon}${s.time}</span>
          </button>
        `;
      }
      if (s.status === 'selected' || s.isSelected) {
        return `
          <button type="button" data-status="selected" title="Horario seleccionado (${s.time} hs)" aria-pressed="true" class="slot-chip-btn slot-selected flex flex-col items-center justify-center rounded-lg border-2 border-transparent bg-gradient-to-br from-teal-500 to-emerald-600 py-2 px-1.5 text-[13px] font-mono font-semibold leading-none text-white scale-105 shadow-[0_0_18px_rgba(45,212,191,0.5)] cursor-pointer transition-all duration-200 hover:-translate-y-0.5 hover:shadow-[0_0_24px_rgba(45,212,191,0.6)] active:scale-95" data-time="${s.time}">
            <span class="flex items-center gap-1.5">${checkIcon}${s.time}</span>
          </button>
        `;
      }
      // Bloques intermedios del rango: se marcan visualmente según la duración elegida
      if (s.inRange) {
        return `
          <button type="button" data-status="available" data-range="true" title="Parte del rango ${s.time} - ${endTimeStr(s.time)} hs (duración ${duration} min)" class="slot-chip-btn slot-available slot-range flex flex-col items-center justify-center rounded-lg border-2 border-teal-500 bg-teal-600 py-2 px-1.5 text-[13px] font-mono font-semibold leading-none text-white cursor-pointer transition-all duration-200 hover:-translate-y-0.5 active:scale-95" data-time="${s.time}">
            <span class="flex items-center gap-1.5">${clockIcon}${s.time}</span>
          </button>
        `;
      }
      return `
        <button type="button" data-status="available" title="Disponible para agendar (${s.time} hs)" class="slot-chip-btn slot-available flex flex-col items-center justify-center rounded-lg border-2 border-teal-500/80 bg-teal-950/40 py-2 px-1.5 text-[13px] font-mono font-semibold leading-none text-teal-300 cursor-pointer transition-all duration-200 hover:-translate-y-0.5 hover:border-teal-400 hover:bg-teal-500/15 hover:shadow-[0_0_14px_rgba(45,212,191,0.35)] active:scale-95" data-time="${s.time}">
          <span class="flex items-center gap-1.5">${clockIcon}${s.time}</span>
        </button>
      `;
    }).join('');

    // Resumen en vivo del rango elegido (+ advertencia si choca con otro horario)
    let summaryText = 'Elige un horario para continuar';
    if (currentTime) {
      const rangeText = `${currentTime} - ${endTimeStr(currentTime)} hs (duración ${duration} min)`;
      summaryText = rangeConflict
        ? `WARNING️ El rango ${rangeText} se superpone con un horario ocupado o bloqueado. Elegí otro inicio o una duración menor.`
        : `Cita: ${rangeText}`;
    }

container.innerHTML = `
      ${chipsHtml}
      <div class="slot-live${rangeConflict ? ' conflict' : ''}" role="status" aria-live="polite">${summaryText}</div>
    `;

    // Selector de duración de cita (se bindea una sola vez)
    const durationSelector = document.getElementById('slotDurationSelector');
    if (durationSelector) {
      const durationBtns = durationSelector.querySelectorAll('button[data-duration]');
      if (durationBtns.length && !durationSelector.dataset.hasListener) {
        durationSelector.dataset.hasListener = 'true';
        durationBtns.forEach(btn => {
          btn.addEventListener('click', () => {
            const formDuration = el('formDuration');
            if (formDuration) formDuration.value = btn.dataset.duration;
            showToast(`Duración seleccionada: ${btn.dataset.duration} min`, 'success');
            // Recalcular rango y resaltar bloques contiguos
            loadSlots(el('formDate')?.value || targetDate, el('formTime')?.value || currentTime);
          });
        });
      }
      // Sincronizar estado activo del segmented control con la duración vigente
      durationBtns.forEach(b => {
        b.classList.toggle('active', b.dataset.duration === String(duration));
      });
    }

    // Listener de clic para seleccionar horario
    container.querySelectorAll('[data-time]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        const chosen = btn.dataset.time;
        if (!chosen) return;
        if (select) select.value = chosen;
        loadSlots(targetDate, chosen);
      });
    });
  }
}

/**
 * Guarda o actualiza un turno con validación estricta de colisión horaria.
 */
export async function saveAppointment() {
  const profId = el('formProfessional')?.value;
  const date = el('formDate')?.value;
  const time = el('formTime')?.value;
  const duration = parseInt(el('formDuration')?.value) || 30;
  const reason = el('formReason')?.value.trim();
  const patientName = el('formPatient')?.value.trim();
  const patientPhone = el('formPhone')?.value.trim();
  const patientEmail = el('formEmail')?.value.trim();

  const existingApt = editingAppointmentId
    ? (state.appointments || []).find(a => a.id === editingAppointmentId)
    : null;

  // En modo edición normal se preservan costo y observación existentes.
  // En "Completar atención" se toman los valores ingresados en el modal.
  const cost = completingAppointmentId
    ? (parseFloat(el('formCost')?.value) || 0)
    : (existingApt ? (parseFloat(existingApt.cost) || 0) : 0);
  const observation = completingAppointmentId
    ? (el('formObs')?.value.trim() || '')
    : (existingApt?.observation || '');

  if (!patientName || !date || !time) {
    showToast('Por favor completá paciente, fecha y horario', 'warning');
    return;
  }

  // Validación de fecha: no puede ser pasada
  const now = new Date();
  const todayStr = formatDate(now);
  if (date < todayStr) {
    showToast('⚠️ No es posible seleccionar fechas pasadas. Seleccioná hoy o una fecha posterior.', 'warning');
    // Corregir automáticamente
    el('formDate').value = todayStr;
    el('formDate').style.borderColor = 'var(--danger)';
    setTimeout(() => {
      if (el('formDate')) el('formDate').style.borderColor = '';
    }, 2500);
    return;
  }

  // 1. Validación de Bloqueo por Emergencia / Feriado
  const blocked = (state.blockedDays || []).find(b => {
    const from = b.date_from || b.date;
    const to = b.date_to || from;
    const inRange = date >= from && date <= to;
    if (!inRange) return false;
    const matchProf = (b.professional_id === 'all' || b.professional_id === profId);
    if (!matchProf) return false;

    const isAllDay = b.all_day !== false && (!b.time_from || !b.time_to);
    if (isAllDay) return true;

    return (time >= b.time_from && time <= b.time_to);
  });

  if (blocked) {
    const blockTimeText = (blocked.time_from && blocked.time_to) ? `en el horario ${blocked.time_from} a ${blocked.time_to} hs` : 'en esta fecha';
    showToast(`No es posible agendar: el profesional no atiende ${blockTimeText} por "${blocked.reason}"`, 'error');
    return;
  }

  // 2. VALIDACIÓN ESTRICTA: Horario ya ocupado por otra cita existente para este profesional
  const [newH, newM] = time.split(':').map(Number);
  const newStartMin = newH * 60 + newM;
  const newEndMin = newStartMin + duration;

  const collision = (state.appointments || []).find(a => {
    if (editingAppointmentId && a.id === editingAppointmentId) return false;
    const isCancelledApt = a.status === 'Cancelado' || a.status === 'cancelled' || String(a.status || '').toLowerCase().includes('cancel');
    if (isCancelledApt) return false;
    if (a.date !== date) return false;

    // Validar profesional coincidente
    const matchProf = !profId || !a.professional_id || a.professional_id === profId;
    if (!matchProf) return false;

    const aDur = parseInt(a.duration) || 30;
    const [aH, aM] = (a.time || '00:00').split(':').map(Number);
    const aStartMin = aH * 60 + aM;
    const aEndMin = aStartMin + aDur;

    return (newStartMin < aEndMin && newEndMin > aStartMin);
  });

  if (collision) {
    showToast(`WARNING️ Horario no disponible: ya existe una cita agendada para "${collision.patient_name || 'otro paciente'}" a las ${collision.time} hs con este profesional. Por favor seleccioná otro horario libre.`, 'error');
    loadSlots(date, time);
    return;
  }

  // 3. VALIDACIÓN ESTRICTA: Fecha y Horario en el Pasado
  if (!editingAppointmentId) {
    if (date < todayStr) {
      showToast('WARNING️ No es posible agendar una cita en una fecha pasada.', 'error');
      return;
    }
    if (date === todayStr && newStartMin < (now.getHours() * 60 + now.getMinutes())) {
      showToast('WARNING️ No es posible agendar en un horario que ya transcurrió el día de hoy.', 'error');
      return;
    }
  } else {
    // Si se está editando una cita existente y se reprograma la fecha u hora
    const originalApt = (state.appointments || []).find(a => a.id === editingAppointmentId);
    if (originalApt) {
      const isDateChanged = originalApt.date !== date;
      const isTimeChanged = originalApt.time !== time;
      if (isDateChanged || isTimeChanged) {
        if (date < todayStr) {
          showToast('WARNING️ No es posible reagendar una cita a una fecha pasada.', 'error');
          return;
        }
        if (date === todayStr && newStartMin < (now.getHours() * 60 + now.getMinutes())) {
          showToast('WARNING️ No es posible reagendar una cita a un horario que ya transcurrió hoy.', 'error');
          return;
        }
      }
    }
  }

  // Resolver patientId
// En modo completar, usar el patient_id de la cita existente para asegurar consistencia
let patientId = el('modal')?.dataset?.patientId || null;

// Priorizar patient_id de la cita existente cuando completamos
if (completingAppointmentId && existingApt?.patient_id) {
  patientId = existingApt.patient_id;
}

// Validar el patientId contra el registro de pacientes solo si no está ya establecido por completar
if (!completingAppointmentId && patientId && Array.isArray(state.patients)) {
  const matched = state.patients.find(p => p.id === patientId);
  if (!matched || matched.name.trim().toLowerCase() !== patientName.toLowerCase()) {
    const nameMatch = state.patients.find(p => p.name.trim().toLowerCase() === patientName.toLowerCase());
    patientId = nameMatch ? nameMatch.id : null;
  }
} else if (!patientId && Array.isArray(state.patients)) {
  const nameMatch = state.patients.find(p => p.name.trim().toLowerCase() === patientName.toLowerCase());
  if (nameMatch) patientId = nameMatch.id;
}

// Asegurar que patientId no sea null cuando hay un patientName - buscar por nombre
if (!patientId && patientName && Array.isArray(state.patients)) {
  const nameMatch = state.patients.find(p => p.name.trim().toLowerCase() === patientName.toLowerCase());
  if (nameMatch) patientId = nameMatch.id;
}

  // Resolver profesional existente
  let prof = null;
  if (Array.isArray(state.professionals) && state.professionals.length > 0) {
    prof = state.professionals.find(p => p.id === profId) || state.professionals[0];
  }

  const wasCancelled = existingApt && (
    existingApt.status === 'Cancelado' ||
    existingApt.status === 'cancelled' ||
    String(existingApt.status || '').toLowerCase().includes('cancel')
  );
  const isRescheduled = !!existingApt && (existingApt.date !== date || existingApt.time !== time);

  // Estado: si está completando, forzar a 'Atendido'; si reagendó, 'Reprogramado'; si reactiva cancelada sin cambios, 'Reservado'; si no, conservar estado existente
  let status;
  if (completingAppointmentId) {
    status = 'Atendido';
  } else if (isRescheduled) {
    status = 'Reprogramado';
  } else if (wasCancelled) {
    status = 'Reservado';
  } else {
    status = existingApt ? (existingApt.status || 'Reservado') : 'Reservado';
  }

  let completionPayment = null;
  if (completingAppointmentId) {
    const paidNow = parseFloat(el('formPaidAmount')?.value) || 0;
    const existingPayments = Array.isArray(existingApt?.payments) ? existingApt.payments : [];
    const paidBefore = existingPayments.reduce((sum, p) => sum + (parseFloat(p.amount) || 0), 0);

    if (paidNow > 0) {
      const paymentMethod = el('formPaymentMethod')?.value || 'CASH';
      const paymentReference = el('formPaymentReference')?.value.trim() || '';
      if (paymentMethod === 'TRANSFER_QR' && !paymentReference) {
        showToast('La referencia es obligatoria para pagos por transferencia / QR', 'warning');
        return;
      }
      if (paidBefore + paidNow > cost + 0.005) {
        showToast(`El monto cobrado supera el costo. Saldo pendiente: $${Math.max(0, cost - paidBefore).toLocaleString('es-AR')}`, 'warning');
        return;
      }
      completionPayment = {
        id: completionPaymentId || (() => {
          const random = (typeof crypto !== 'undefined' && crypto.randomUUID)
            ? crypto.randomUUID().replace(/-/g, '')
            : `${Date.now()}${Math.random().toString(16).slice(2)}`;
          return `pay_${random}`;
        })(),
        amount: paidNow,
        method: paymentMethod,
        reference: paymentReference,
        note: observation,
        date: new Date().toISOString().slice(0, 16).replace('T', ' '),
        registeredBy: state.user?.name || ''
      };
    }
  }

  const payload = {
    id: editingAppointmentId,
    patient_id: patientId,
    professional_id: prof ? prof.id : (profId || null),
    professional_name: prof ? prof.name : '',
    date,
    time,
    start_time: time,
    duration,
    reason,
    patient_name: patientName,
    patient_phone: patientPhone,
    patient_email: patientEmail,
    cost,
    observation,
    status,
    ...(completingAppointmentId && completionPayment
      ? {
          payments: (existingApt?.payments || []).some(p => p.id === completionPayment.id)
            ? existingApt.payments
            : [...(existingApt?.payments || []), completionPayment]
        }
      : {})
  };

  const saveButton = el('saveApt') || el('saveAppointment');
  if (appointmentSaving) return; // doble clic: un solo envío
  appointmentSaving = true;
  if (saveButton) saveButton.disabled = true;

  try {
    const method = editingAppointmentId ? 'PATCH' : 'POST';
    const res = await apiFetch(api.appointments, {
      method,
      body: JSON.stringify(payload)
    });
    const saved = res?.appointment || payload;

    if (editingAppointmentId && Array.isArray(state.appointments)) {
      const idx = state.appointments.findIndex(a => a.id === editingAppointmentId);
      if (idx !== -1) {
        state.appointments[idx] = {
          ...state.appointments[idx],
          ...saved,
          status
        };
      }
    }

    // Backfill: si el paciente existe y no tiene teléfono registrado, actualizarlo con el del formulario
    if (patientId && patientPhone && Array.isArray(state.patients)) {
      const patient = state.patients.find(p => p.id === patientId);
      if (patient && !patient.phone) {
        try {
          await apiFetch(`${api.patients}/${patientId}`, {
            method: 'PATCH',
            body: JSON.stringify({ phone: patientPhone })
          });
          patient.phone = patientPhone;
          if (foundPatient) foundPatient.phone = patientPhone;
        } catch (e) {
          // No falla si no se puede actualizar - el turno se guardó correctamente
        }
      }
    }

    // NOTA: El ingreso en tesorería al completar atención (estado -> Atendido)
    // se maneja ATÓMICAMENTE en el backend (api/appointments.php) dentro de la misma
    // transacción que actualiza la cita. El frontend NO debe llamarlo aparte para evitar
    // duplicados y garantizar idempotencia (referenceId = appointment_id).

    const toastMsg = completingAppointmentId
      ? (completionPayment
        ? 'Atención completada. Pago registrado en tesorería.'
        : (cost > 0
          ? `Atención completada. Sin cobro registrado: saldo pendiente $${cost.toLocaleString('es-AR')}.`
          : 'Atención completada sin costo registrado.'))
      : (isRescheduled
        ? 'Cita reprogramada con éxito'
        : (wasCancelled
          ? 'Cita reactivada con éxito'
          : (editingAppointmentId ? 'Turno actualizado con éxito' : 'Turno agendado con éxito')));
    showToast(toastMsg, 'success');
    closeModal();

    const targetDateObj = new Date(date + 'T00:00:00');
    if (!isNaN(targetDateObj.getTime())) {
      state.selectedDate = targetDateObj;
      state.monthDate = new Date(targetDateObj.getFullYear(), targetDateObj.getMonth(), 1);
    }
    loadMonth();
    // Recargar datos de tesorería si se completó una consulta
    // IMPORTANTE: Esperar a que se complete la recarga para evitar race conditions
    if (completingAppointmentId && typeof window.loadTreasuryData === 'function') {
      try {
        await window.loadTreasuryData();
      } catch (e) {
        console.warn('No se pudo actualizar tesorería:', e);
      }
    }
  } catch (err) {
    showToast(err.message || 'Error al guardar el turno', 'error');
  } finally {
    appointmentSaving = false;
    if (saveButton) saveButton.disabled = false;
  }
}

/**
 * Cancela o reactiva la cita actualmente abierta en edición, permitiendo reprogramar fecha y hora
 */
export async function toggleCancelAppointment() {
  if (!editingAppointmentId) return;
  const apt = (state.appointments || []).find(a => a.id === editingAppointmentId);
  if (!apt) return;

  const isCurrentlyCancelled = apt.status === 'Cancelado' || apt.status === 'cancelled' || String(apt.status || '').toLowerCase().includes('cancel');
  const formDate = el('formDate');
  const formTime = el('formTime');
  const formProf = el('formProfessional');
  const formDuration = el('formDuration');

  const newDate = formDate?.value || apt.date;
  const newTime = formTime?.value || apt.time;
  const newProf = formProf?.value || apt.professional_id;
  const newDuration = parseInt(formDuration?.value) || parseInt(apt.duration) || 30;

  const isRescheduled = isCurrentlyCancelled && (newDate !== apt.date || newTime !== apt.time);
  const targetStatus = isCurrentlyCancelled
    ? (isRescheduled ? 'Reprogramado' : 'Reservado')
    : 'Cancelado';

  if (isCurrentlyCancelled) {
    const now = new Date();
    const todayStr = formatDate(now);
    const currentMinutesNow = now.getHours() * 60 + now.getMinutes();
    const [nH, nM] = (newTime || '00:00').split(':').map(Number);
    const newStartMin = nH * 60 + nM;
    const newEndMin = newStartMin + newDuration;

    if (newDate < todayStr) {
      showToast('WARNING️ No es posible reactivar una cita en una fecha pasada. Por favor seleccioná una fecha actual o posterior.', 'error');
      return;
    }
    if (newDate === todayStr && newStartMin < currentMinutesNow) {
      showToast('WARNING️ No es posible reactivar en un horario que ya transcurrió hoy.', 'error');
      return;
    }

    // Validar colisión de turnos
    const collision = (state.appointments || []).find(a => {
      if (a.id === editingAppointmentId) return false;
      if (a.status === 'Cancelado') return false;
      if (a.date !== newDate) return false;
      const matchProf = !newProf || !a.professional_id || a.professional_id === newProf;
      if (!matchProf) return false;
      const aDur = parseInt(a.duration) || 30;
      const [aH, aM] = (a.time || '00:00').split(':').map(Number);
      const aStartMin = aH * 60 + aM;
      const aEndMin = aStartMin + aDur;
      return (newStartMin < aEndMin && newEndMin > aStartMin);
    });

    if (collision) {
      showToast(`WARNING️ Horario ocupado: ya existe una cita para "${collision.patient_name || 'otro paciente'}" a las ${collision.time} hs. Por favor seleccioná otro horario libre.`, 'error');
      loadSlots(newDate, newTime);
      return;
    }
  }

  // isRescheduled ya calculado arriba
  const confirmMsg = isCurrentlyCancelled
    ? (isRescheduled
        ? `¿Deseas reactivar y reprogramar la cita de "${apt.patient_name}" para el ${newDate} a las ${newTime} hs?`
        : `¿Deseas reactivar la cita de "${apt.patient_name}" para el ${newDate} a las ${newTime} hs?`)
    : `¿Estás seguro de que deseas cancelar la cita de "${apt.patient_name}" (${apt.date} a las ${apt.time} hs)?\n\nEl horario se liberará en la agenda para que otros pacientes puedan agendarse.`;

  if (!confirm(confirmMsg)) return;

  try {
    const patchBody = { id: editingAppointmentId, status: targetStatus };
    if (isCurrentlyCancelled) {
      patchBody.date = newDate;
      patchBody.time = newTime;
      patchBody.duration = newDuration;
      if (newProf) {
        patchBody.professional_id = newProf;
        const profObj = (state.professionals || []).find(p => p.id === newProf);
        if (profObj) patchBody.professional_name = profObj.name;
      }
    }

    await apiFetch(api.appointments, {
      method: 'PATCH',
      body: JSON.stringify(patchBody)
    });

    apt.status = targetStatus;
    if (isCurrentlyCancelled) {
      apt.date = newDate;
      apt.time = newTime;
      apt.duration = newDuration;
      if (newProf) {
        apt.professional_id = newProf;
        const profObj = (state.professionals || []).find(p => p.id === newProf);
        if (profObj) apt.professional_name = profObj.name;
      }
    }

    showToast(
      isCurrentlyCancelled
        ? (isRescheduled ? 'Cita reactivada y reprogramada con éxito' : 'Cita reactivada con éxito')
        : 'Cita marcada como Cancelada (Horario liberado)',
      'success'
    );
    closeModal();
    loadMonth();
  } catch (err) {
    showToast(err.message || 'Error al actualizar el estado de la cita', 'error');
  }
}

/**
 * Marca la cita como "En curso": la consulta con el paciente está en atención
 * Valida que NO exista otra cita en curso antes de proceder
 */
window.startApt = async (aptId) => {
  const apt = (state.appointments || []).find(a => a.id === aptId);
  if (!apt) return;

  // --- NUEVA VALIDACIÓN: impedimos 2 citas "En curso" simultáneas ---
  // Solo considerar citas del mismo día o futuras (no bloquear por citas pasadas)
  const todayStr = formatDate(new Date());
  const activeApt = (state.appointments || []).find(
    a => a.id !== aptId && 
         (a.status === 'En curso' || String(a.status || '').toLowerCase().includes('en curso')) &&
         (a.date >= todayStr)
  );
  if (activeApt) {
    showToast(`No puedes iniciar esta cita. Actualmente la cita de "${activeApt.patient_name || 'otro paciente'}" (${activeApt.date} ${activeApt.time}) está En Curso. Finalízala primero.`, 'error');
    return;
  }

  // Validación: margen de 5 horas — se puede iniciar si el horario no pasó hace más de 5h
  const now = new Date();
  const timeClean = apt.time && apt.time.length === 5 ? apt.time : '00:00';
  const aptDateTime = new Date(`${apt.date}T${timeClean}:00`);
  const fiveHoursAgo = new Date(now.getTime() - 5 * 60 * 60 * 1000);
  if (aptDateTime < fiveHoursAgo) {
    showToast(`No es posible iniciar esta cita. El horario (${apt.time} hs) superó el margen de 5 horas permitido.`, 'error');
    return;
  }

  // Validación: la cita no puede iniciar dentro de un horario bloqueado (ausencia / cierre)
  const blockInfo = checkIsTimeBlocked(apt.date, apt.time, apt.professional_id || state.selectedProfessional);
  if (blockInfo) {
    showBlockedNotificationToast({
      patientName: apt.patient_name || 'Paciente',
      phone: resolvePatientPhone(apt),
      date: apt.date,
      time: apt.time,
      reason: blockInfo.reason || 'Bloqueo de agenda',
      blockText: describeBlock(blockInfo)
    });
    return;
  }

  // Confirmación antes de iniciar
  const confirmed = await showConfirmDialog({
    title: 'Iniciar consulta',
    message: `¿Confirmás iniciar la consulta de <strong>${apt.patient_name || 'este paciente'}</strong> (${apt.time} hs)?`,
    confirmLabel: 'Sí, iniciar',
    cancelLabel: 'Cancelar'
  });
  if (!confirmed) return;

  try {
    await apiFetch(api.appointments, {
      method: 'PATCH',
      body: JSON.stringify({ id: aptId, status: 'En curso' })
    });
    apt.status = 'En curso';
    showToast('Consulta iniciada: la cita está ahora en curso', 'success');
    loadMonth();
  } catch (err) {
    showToast(err.message || 'Error al iniciar la consulta', 'error');
  }
};

/**
 * Abre el diálogo de confirmación para completar una consulta en curso
 */
window.completeApt = async (aptId) => {
  const apt = (state.appointments || []).find(a => a.id === aptId);
  if (!apt) return;

  if (String(apt.status || '').toLowerCase() !== 'en curso') {
    showToast('La consulta debe estar "En curso" para completarse. Primero usá el botón Iniciar.', 'warning');
    return;
  }

  // Preguntar si quiere generar un pago
  const shouldGeneratePayment = confirm(`¿Desea generar un pago para la cita de "${apt.patient_name || 'paciente'}" terminada el ${apt.date} a las ${apt.time || '—'} hs?\n\nSeleccioná "Aceptar" para registrar el cobro inmediatamente o "Cancelar" para finalizar la cita sin pago.`);
  
  if (!shouldGeneratePayment) {
    // Finalizar sin pago - solo cambiar estado
    try {
      await apiFetch(api.appointments, {
        method: 'PATCH',
        body: JSON.stringify({ 
          id: apt.id, 
          status: 'finalizado' 
        })
      });
      showToast(`Cita finalizada sin cobro.`, 'success');
      return;
    } catch (e) {
      console.error('Error al finalizar cita:', e);
      showToast('Error al finalizar la cita.', 'error');
      return;
    }
  }

  // Abrir modal en modo completar con campos de tratamiento y costo
  openModal({ appointment: apt, completing: true });
};

/**
 * Elimina permanentemente la cita de la base de datos
 */
export async function openTrashModal() {
  const modal = el('trashModal');
  if (!modal) return;
  modal.classList.remove('hidden');
  await loadTrashList();
}

export function closeTrashModal() {
  el('trashModal')?.classList.add('hidden');
}

async function loadTrashList() {
  const container = el('trashList');
  if (!container) return;
  container.innerHTML = '<p class="muted"><i class="fas fa-spinner fa-spin"></i> Cargando...</p>';
  try {
    const res = await apiFetch(`${api.appointments}?deleted_only=1`);
    const items = res.appointments || [];
    if (items.length === 0) {
      container.innerHTML = '<p class="muted">No hay citas eliminadas.</p>';
      // hide vaciar button
      const vb = el('vaciarPapeleraBtn'); if (vb) vb.style.display = 'none';
      return;
    }
    const vb = el('vaciarPapeleraBtn'); if (vb) vb.style.display = 'inline-flex';
    container.innerHTML = items.map(a => `
      <div class="card" style="padding:10px; display:flex; justify-content:space-between; align-items:center; gap:10px;">
        <div>
          <strong>${a.patient_name || 'Paciente'}</strong>
          <div class="muted" style="font-size:0.8rem;">${a.date || ''} ${a.time || ''} hs · ${a.reason || ''}</div>
          <div class="muted" style="font-size:0.75rem;">Eliminada: ${a.deleted_at || a.status || '—'}</div>
        </div>
        <div style="display:flex; gap:6px;">
          <button type="button" class="btn btn--secondary" onclick="window.restoreAppointment('${a.id}')">
            <i class="fas fa-undo"></i> Restaurar
          </button>
          <button type="button" class="btn btn--danger" onclick="window.permanentDeleteAppointment('${a.id}')">
            <i class="fas fa-trash"></i>
          </button>
        </div>
      </div>
    `).join('');
  } catch (err) {
    container.innerHTML = '<p class="muted" style="color:var(--danger);">Error al cargar papelera.</p>';
  }
}

export async function restoreAppointment(id) {
  if (!id) return;
  if (!confirm('¿Restaurar esta cita a la agenda?')) return;
  try {
    await apiFetch(api.appointments, {
      method: 'PATCH',
      body: JSON.stringify({ id, restore: true })
    });
    showToast('Cita restaurada con éxito', 'success');
    await loadTrashList();
    loadMonth();
  } catch (err) {
    showToast(err.message || 'Error al restaurar la cita', 'error');
  }
}
window.restoreAppointment = restoreAppointment;

export async function permanentDeleteAppointment(id) {
  if (!id) return;
  if (!confirm('¿Eliminar definitivamente esta cita? Esta acción no se puede deshacer.')) return;
  try {
    await apiFetch(`${api.appointments}?id=${encodeURIComponent(id)}&hard=1`, { method: 'DELETE' });
    showToast('Cita eliminada definitivamente', 'success');
    await loadTrashList();
  } catch (err) {
    showToast(err.message || 'Error al eliminar', 'error');
  }
}
window.permanentDeleteAppointment = permanentDeleteAppointment;

export async function vaciarPapelera() {
  if (!confirm('¿Vaciar toda la papelera? Se eliminarán definitivamente todas las citas eliminadas.')) return;
  try {
    await apiFetch(`${api.appointments}?vaciar=1`, { method: 'DELETE' });
    showToast('Papelera vaciada', 'success');
    await loadTrashList();
    loadMonth();
  } catch (err) {
    showToast(err.message || 'Error al vaciar papelera', 'error');
  }
}
window.vaciarPapelera = vaciarPapelera;

export async function deleteAppointment() {
  if (!editingAppointmentId) return;
  const apt = (state.appointments || []).find(a => a.id === editingAppointmentId);
  const patName = apt ? apt.patient_name : 'esta cita';

  const confirmMsg = `🗑️ Eliminar cita\n\n¿Deseas eliminar la cita de "${patName}"?\n\nLa cita se moverá a la papelera (auditoría) y no se perderá permanentemente.`;
  if (!confirm(confirmMsg)) return;

  try {
    await apiFetch(`${api.appointments}?id=${encodeURIComponent(editingAppointmentId)}`, {
      method: 'DELETE'
    });

    // Eliminar del estado local
    if (Array.isArray(state.appointments)) {
      state.appointments = state.appointments.filter(a => a.id !== editingAppointmentId);
    }

    showToast('Cita eliminada (conservada en papelera para auditoría)', 'success');
    closeModal();
    loadMonth();
  } catch (err) {
    showToast(err.message || 'Error al eliminar la cita', 'error');
  }
}
window.deleteApt = deleteAppointment;
window.cancelApt = toggleCancelAppointment;

// Modal de Perfil & Apariencia
export function openProfile() {
  const modal = el('profileModal');
  if (!modal) return;

  let prof = null;
  if (state.user && state.professionals && state.professionals.length > 0) {
    prof = state.professionals.find(p => 
      (p.email && state.user.email && p.email.toLowerCase() === state.user.email.toLowerCase()) ||
      (p.name && state.user.name && p.name.toLowerCase().includes(state.user.name.toLowerCase()))
    );
  }

  if (el('profileEmail')) el('profileEmail').value = state.user?.email || 'contacto@consultorios.pro';
  if (el('profilePhone')) el('profilePhone').value = state.user?.phone || '+593991234567';
  if (el('profileLicenseCode')) el('profileLicenseCode').value = state.user?.license_code || prof?.license_code || '';
  if (el('profilePass')) el('profilePass').value = '';

  modal.classList.remove('hidden');
}

export function closeProfile() {
  el('profileModal')?.classList.add('hidden');
}

export function openProfileEmergencyBlock() {
  closeProfile();
  // Buscar profesional asociado al usuario o usar el seleccionado / primer profesional
  let prof = null;
  if (state.user && state.professionals && state.professionals.length > 0) {
    prof = state.professionals.find(p => 
      (p.email && state.user.email && p.email.toLowerCase() === state.user.email.toLowerCase()) ||
      (p.name && state.user.name && p.name.toLowerCase().includes(state.user.name.toLowerCase()))
    );
  }
  if (!prof && state.selectedProfessional) {
    prof = state.professionals.find(p => p.id === state.selectedProfessional);
  }
  if (!prof && state.professionals && state.professionals.length > 0) {
    prof = state.professionals[0];
  }

  if (prof && window.openDoctorEmergencyBlock) {
    window.openDoctorEmergencyBlock(prof.id);
  } else {
    // Si no hay profesional específico, abrir modal general
    const blockedBtn = el('blockedDaysBtn');
    if (blockedBtn) blockedBtn.click();
  }
}

export async function saveProfile() {
  const email = el('profileEmail')?.value.trim();
  const phone = el('profilePhone')?.value.trim();
  const licenseCode = el('profileLicenseCode')?.value.trim() || '';

  try {
    await apiFetch(api.profile, {
      method: 'PATCH',
      body: JSON.stringify({ email, phone, license_code: licenseCode })
    });

    if (state.user) {
      state.user.email = email;
      state.user.phone = phone;
      state.user.license_code = licenseCode;
    }

    // Also update matching professional in state.professionals
    if (state.professionals) {
      const prof = state.professionals.find(p => 
        (p.email && email && p.email.toLowerCase() === email.toLowerCase()) ||
        (p.name && state.user?.name && p.name.toLowerCase().includes(state.user.name.toLowerCase()))
      );
      if (prof) {
        prof.license_code = licenseCode;
        if (email) prof.email = email;
        if (phone) prof.phone = phone;
      }
    }

    showToast('Perfil actualizado correctamente', 'success');
    closeProfile();
  } catch (err) {
    showToast(err.message || 'Error al actualizar perfil', 'error');
  }
}

export function openAppearanceModal() {
  syncAppearanceUI();
  el('appearanceModal')?.classList.remove('hidden');
}

export function closeAppearanceModal() {
  el('appearanceModal')?.classList.add('hidden');
}

// Estado temporal o activo de apariencia
let currentAppearance = {
  theme: localStorage.getItem('doctor2_theme') || 'light',
  fontSize: localStorage.getItem('doctor2_fontSize') || 'normal',
  density: localStorage.getItem('doctor2_density') || 'normal',
  sidebar: localStorage.getItem('doctor2_sidebar') || 'fixed'
};

export function initAppearance() {
  setTheme(currentAppearance.theme, true);
  setFontSize(currentAppearance.fontSize, true);
  setAgendaDensity(currentAppearance.density, true);
  setSidebarMode(currentAppearance.sidebar, true);
}

function syncAppearanceUI() {
  // 1. Temas
  document.querySelectorAll('.theme-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.theme === currentAppearance.theme);
  });
  // 2. Fuente
  document.querySelectorAll('.size-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.size === currentAppearance.fontSize);
  });
  // 3. Densidad
  document.querySelectorAll('.density-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.density === currentAppearance.density);
  });
  // 4. Sidebar
  document.querySelectorAll('.sidebar-btn').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.sidebar === currentAppearance.sidebar);
  });
}

export function setTheme(themeName, silent = false) {
  currentAppearance.theme = themeName;
  document.documentElement.setAttribute('data-theme', themeName);
  localStorage.setItem('doctor2_theme', themeName);
  
  document.querySelectorAll('.theme-btn').forEach(b => {
    b.classList.toggle('active', b.dataset.theme === themeName);
  });

  if (!silent) {
    const themeLabels = {
      dark: 'Oscuro',
      light: 'Claro',
      blue: 'Azul Cyber',
      green: 'Verde Esmeralda',
      purple: 'Violeta Velvet',
      rose: 'Rosa Coral',
      amber: 'Ámbar Solar',
      teal: 'Turquesa Mint'
    };
    showToast(`Tema ${themeLabels[themeName] || themeName} aplicado`, 'info');
  }
}

export function setFontSize(size, silent = false) {
  currentAppearance.fontSize = size;
  document.documentElement.setAttribute('data-font-size', size);
  localStorage.setItem('doctor2_fontSize', size);

  document.querySelectorAll('.size-btn').forEach(b => {
    b.classList.toggle('active', b.dataset.size === size);
  });

  if (!silent) {
    showToast(`Tamaño de texto: ${size === 'small' ? 'Pequeño' : size === 'large' ? 'Grande' : 'Normal'}`, 'info');
  }
}

export function setAgendaDensity(density, silent = false) {
  currentAppearance.density = density;
  document.documentElement.setAttribute('data-agenda-density', density);
  localStorage.setItem('doctor2_density', density);

  document.querySelectorAll('.density-btn').forEach(b => {
    b.classList.toggle('active', b.dataset.density === density);
  });

  if (!silent) {
    showToast(`Distribución de agenda: ${density}`, 'info');
  }
}

export function setSidebarMode(mode, silent = false) {
  currentAppearance.sidebar = mode;
  document.documentElement.setAttribute('data-sidebar-mode', mode);
  localStorage.setItem('doctor2_sidebar', mode);

  document.querySelectorAll('.sidebar-btn').forEach(b => {
    b.classList.toggle('active', b.dataset.sidebar === mode);
  });

  if (!silent) {
    showToast(`Menú lateral: ${mode === 'auto' ? 'Automático (al pasar el mouse)' : 'Fijo'}`, 'info');
  }
}

export function saveAppearanceSettings() {
  if (state.user) {
    state.user.appearance = { ...currentAppearance };
    apiFetch(api.profile, {
      method: 'PATCH',
      body: JSON.stringify({ appearance: currentAppearance })
    }).catch(() => {});
  }
  showToast('Preferencias de apariencia guardadas con éxito', 'success');
  closeAppearanceModal();
}

export function resetAppearanceSettings() {
  setTheme('light');
  setFontSize('normal');
  setAgendaDensity('normal');
  setSidebarMode('fixed');
  saveAppearanceSettings();
  showToast('Apariencia restablecida a valores por defecto', 'info');
}

// Exponer funciones en window para invocación desde el DOM
window.setTheme = setTheme;
window.setFontSize = setFontSize;
window.setAgendaDensity = setAgendaDensity;
window.setSidebarMode = setSidebarMode;
window.saveAppearanceSettings = saveAppearanceSettings;
window.resetAppearanceSettings = resetAppearanceSettings;

// Placeholders de Ajustes Avanzados
export function importBackup(file) { showToast(`Copia ${file.name} restaurada`, 'success'); }

// El guardado del bloqueo de horario vive en app-blocked-days.js (saveBlockedDay):
// cancela los turnos afectados vía API y refresca la agenda / timeline.

// Placeholders de Ajustes Avanzados
export function resetSystem() { if (confirm('¿Estás seguro de reiniciar los datos?')) showToast('Sistema reiniciado', 'info'); }
export function saveMenuPermissions() { showToast('Permisos guardados', 'success'); }
export function saveCountryCode() { showToast('Código de país guardado', 'success'); }
export function saveSheetsSyncSettings() { showToast('Sincronización configurada', 'success'); }
export function exportBackup() { showToast('Copia de seguridad descargada', 'success'); }
export function triggerImportBackup() { el('backupFileInput')?.click(); }
