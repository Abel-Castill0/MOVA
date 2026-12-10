<template>
  <AppLayout title="Verificación de profesores">
    <div class="space-y-8">
      <h2 class="text-2xl font-bold text-gray-900">Verificación de profesores</h2>

      <!-- ── Pendientes ──────────────────────────────────────────────────────── -->
      <section>
        <h3 class="text-base font-bold text-slate-700 mb-3">
          Pendientes de verificación ({{ pendingTeachers.length }})
        </h3>

        <div v-if="!pendingTeachers.length" class="text-center py-12 bg-white rounded-xl border border-gray-200">
          <div class="text-4xl mb-2">✅</div>
          <p class="text-gray-500 text-sm">No hay profesores pendientes</p>
        </div>

        <div v-else class="space-y-4">
          <div v-for="t in pendingTeachers" :key="t.id" class="bg-white rounded-xl border border-gray-200 p-5">
            <div class="flex items-start justify-between gap-4">
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-3 mb-2">
                  <div class="w-10 h-10 bg-brand-100 rounded-full flex items-center justify-center text-brand-700 font-bold flex-shrink-0">
                    {{ t.user?.name?.charAt(0) }}
                  </div>
                  <div>
                    <p class="font-semibold text-gray-900">{{ t.user?.name }}</p>
                    <p class="text-sm text-gray-500">{{ t.user?.email }}</p>
                  </div>
                </div>
                <p class="text-sm text-gray-600 mb-2">{{ t.bio || 'Sin descripción' }}</p>
                <div class="flex flex-wrap items-center gap-2">
                  <span v-for="s in t.subjects" :key="s.id"
                    class="text-xs bg-brand-50 text-brand-700 px-2 py-0.5 rounded">{{ s.name }}</span>
                </div>
                <div v-if="t.education_levels?.length" class="mt-2 flex flex-wrap items-center gap-1.5" :data-testid="`admin-levels-${t.id}`">
                  <span class="text-xs font-semibold text-gray-500">Niveles:</span>
                  <span v-for="l in t.education_levels" :key="l.id"
                    :class="['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold', l.is_verified ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800']">
                    {{ l.name }} {{ l.is_verified ? '✓' : '(pendiente)' }}
                    <Link v-if="!l.is_verified" :href="route('admin.teachers.levels.verify', [t.id, l.id])" method="post" as="button" preserve-scroll
                      class="ml-1 rounded bg-emerald-600 px-1.5 text-[11px] font-bold text-white hover:bg-emerald-700">Aprobar</Link>
                    <Link v-else :href="route('admin.teachers.levels.revoke', [t.id, l.id])" method="post" as="button" preserve-scroll
                      class="ml-1 rounded bg-white px-1.5 text-[11px] font-bold text-red-700 ring-1 ring-red-200 hover:bg-red-50">Revocar</Link>
                  </span>
                </div>
                <p v-else class="mt-2 text-xs text-gray-500">Sin niveles elegidos: al verificar recibe Primaria y Secundaria.</p>
                <p class="mt-1 text-xs text-gray-500">Verificar aprueba también todos sus niveles pendientes.</p>
              </div>
              <div class="flex gap-2 flex-shrink-0">
                <Link :href="route('admin.teachers.verify', t.id)" method="post" as="button" :data="{ level_ids: (t.education_levels ?? []).map((l) => l.id) }"
                  class="px-4 py-2 bg-green-600 text-white text-sm font-semibold rounded-lg hover:bg-green-700 transition-colors">
                  Verificar
                </Link>
                <button @click="openRejectModal(t)"
                  class="px-4 py-2 bg-red-100 text-red-700 text-sm font-semibold rounded-lg hover:bg-red-200 transition-colors">
                  Rechazar
                </button>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- ── Niveles nuevos de profesores ya verificados ─────────────────────── -->
      <section v-if="levelRequests.length" data-testid="level-requests">
        <h3 class="text-base font-bold text-slate-700 mb-3">Niveles por aprobar ({{ levelRequests.length }})</h3>
        <div class="space-y-3">
          <div v-for="t in levelRequests" :key="t.id" class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="font-semibold text-gray-900">{{ t.user?.name }} <span class="text-sm font-normal text-gray-500">{{ t.user?.email }}</span></p>
                <div v-if="t.education_levels?.length" class="mt-2 flex flex-wrap items-center gap-1.5" :data-testid="`admin-levels-${t.id}`">
                  <span class="text-xs font-semibold text-gray-500">Niveles:</span>
                  <span v-for="l in t.education_levels" :key="l.id"
                    :class="['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold', l.is_verified ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800']">
                    {{ l.name }} {{ l.is_verified ? '✓' : '(pendiente)' }}
                    <Link v-if="!l.is_verified" :href="route('admin.teachers.levels.verify', [t.id, l.id])" method="post" as="button" preserve-scroll
                      class="ml-1 rounded bg-emerald-600 px-1.5 text-[11px] font-bold text-white hover:bg-emerald-700">Aprobar</Link>
                    <Link v-else :href="route('admin.teachers.levels.revoke', [t.id, l.id])" method="post" as="button" preserve-scroll
                      class="ml-1 rounded bg-white px-1.5 text-[11px] font-bold text-red-700 ring-1 ring-red-200 hover:bg-red-50">Revocar</Link>
                  </span>
                </div>
                          </div>
        </div>
      </section>

      <!-- ── Rechazados ──────────────────────────────────────────────────────── -->
      <section v-if="rejectedTeachers.length">
        <h3 class="text-base font-bold text-slate-700 mb-3">
          Rechazados anteriormente ({{ rejectedTeachers.length }})
        </h3>
        <div class="space-y-4">
          <div v-for="t in rejectedTeachers" :key="t.id"
            class="bg-white rounded-xl border border-red-100 p-5 opacity-80">
            <div class="flex items-start justify-between gap-4">
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-3 mb-2">
                  <div class="w-10 h-10 bg-red-100 rounded-full flex items-center justify-center text-red-600 font-bold flex-shrink-0">
                    {{ t.user?.name?.charAt(0) }}
                  </div>
                  <div>
                    <p class="font-semibold text-gray-900">{{ t.user?.name }}</p>
                    <p class="text-sm text-gray-500">{{ t.user?.email }}</p>
                  </div>
                </div>
                <div class="text-xs text-red-700 bg-red-50 rounded-lg px-3 py-2 space-y-0.5 mt-2">
                  <p><span class="font-semibold">Rechazado el:</span> {{ fmtDate(t.rejected_at) }}</p>
                  <p><span class="font-semibold">Motivo:</span> {{ t.rejection_reason }}</p>
                  <p v-if="t.reviewed_by">
                    <span class="font-semibold">Revisado por:</span> {{ t.reviewed_by?.name }}
                  </p>
                </div>
              </div>
              <div class="flex-shrink-0">
                <Link :href="route('admin.teachers.verify', t.id)" method="post" as="button" :data="{ level_ids: (t.education_levels ?? []).map((l) => l.id) }"
                  class="px-4 py-2 bg-brand-100 text-brand-700 text-sm font-semibold rounded-lg hover:bg-brand-200 transition-colors">
                  Re-verificar
                </Link>
              </div>
            </div>
          </div>
        </div>
      </section>
    </div>

    <!-- ── Modal de rechazo ────────────────────────────────────────────────── -->
    <div v-if="rejectTarget" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl border border-gray-200 p-6 w-full max-w-sm">
        <h3 class="font-bold text-gray-900 mb-1">Rechazar perfil docente</h3>
        <p class="text-sm text-gray-500 mb-4">
          El perfil de <strong>{{ rejectTarget.user?.name }}</strong> no será eliminado.<br>
          El profesor recibirá una notificación con el motivo.
        </p>
        <textarea v-model="rejectReason" rows="3"
          placeholder="Motivo del rechazo (obligatorio, mínimo 10 caracteres)"
          class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400 mb-1" />
        <p v-if="rejectError" class="text-xs text-red-600 mb-2">{{ rejectError }}</p>
        <div class="flex gap-2 mt-3">
          <button @click="closeRejectModal"
            class="flex-1 px-4 py-2 text-sm text-gray-600 border border-gray-200 rounded-lg hover:bg-gray-50 transition-colors">
            Cancelar
          </button>
          <button @click="submitReject" :disabled="rejecting"
            class="flex-1 px-4 py-2 text-sm font-semibold text-white bg-red-600 hover:bg-red-700 rounded-lg transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
            {{ rejecting ? 'Rechazando…' : 'Confirmar rechazo' }}
          </button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'

defineProps({
  pendingTeachers:  { type: Array, default: () => [] },
  rejectedTeachers: { type: Array, default: () => [] },
  levelRequests:    { type: Array, default: () => [] },
  educationLevels:  { type: Array, default: () => [] },
})

const rejectTarget = ref(null)
const rejectReason = ref('')
const rejectError  = ref('')
const rejecting    = ref(false)

function openRejectModal(teacher) {
  rejectTarget.value = teacher
  rejectReason.value = ''
  rejectError.value  = ''
}

function closeRejectModal() {
  rejectTarget.value = null
  rejectReason.value = ''
  rejectError.value  = ''
}

// F-12: sin guard, un doble clic enviaba dos rechazos.
function submitReject() {
  if (rejecting.value) return
  if (rejectReason.value.trim().length < 10) {
    rejectError.value = 'El motivo debe tener al menos 10 caracteres.'
    return
  }
  rejecting.value = true
  router.post(
    route('admin.teachers.reject', rejectTarget.value.id),
    { reason: rejectReason.value.trim() },
    {
      onSuccess: () => closeRejectModal(),
      onError: (errors) => { rejectError.value = errors.reason ?? 'No se pudo rechazar al profesor.' },
      onFinish: () => { rejecting.value = false },
    }
  )
}

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('es-ES', { timeZone: 'America/Lima', day: 'numeric', month: 'short', year: 'numeric' })
}
</script>
