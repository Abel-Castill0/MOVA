<script setup>
import { Check, Clock } from 'lucide-vue-next'

/**
 * Niveles educativos que el profesor dicta (catálogo cerrado, sin texto libre). Cada uno muestra su tarifa Base y PRO
 * y, si ya lo pidió antes, si está verificado o pendiente de aprobación del admin. El valor es una lista de ids;
 * el servidor nunca deja que el profesor marque un nivel como verificado.
 */
const props = defineProps({
  levels: { type: Array, required: true }, // [{ id, name, base_price, pro_price, credits_cost }]
  status: { type: Array, default: () => [] }, // [{ id, is_verified }] niveles ya pedidos
})

const selected = defineModel({ type: Array, default: () => [] })

const statusOf = (id) => props.status.find((s) => s.id === id)
const money = (value) => `S/ ${Number(value)}`

function toggle(id) {
  selected.value = selected.value.includes(id) ? selected.value.filter((x) => x !== id) : [...selected.value, id]
}
</script>

<template>
  <fieldset class="grid grid-cols-1 gap-2 min-[420px]:grid-cols-2">
    <legend class="sr-only">Niveles educativos</legend>
    <label
      v-for="level in levels"
      :key="level.id"
      :class="[
        'flex min-h-[64px] cursor-pointer items-start gap-3 rounded-xl border px-3 py-2.5 text-sm transition-colors focus-within:ring-2 focus-within:ring-brand-300',
        selected.includes(level.id) ? 'border-brand-500 bg-brand-50' : 'border-slate-200 bg-white hover:border-brand-300',
      ]"
    >
      <input type="checkbox" class="mt-1 h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500" :checked="selected.includes(level.id)" @change="toggle(level.id)" />
      <span class="min-w-0 flex-1">
        <span class="block font-bold text-slate-900">{{ level.name }}</span>
        <span class="block text-xs text-slate-600">{{ money(level.base_price) }}/h · PRO {{ money(level.pro_price) }}/h</span>
        <span v-if="statusOf(level.id)?.is_verified" class="mt-1 inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">
          <Check class="h-3 w-3" aria-hidden="true" /> Verificado
        </span>
        <span v-else-if="statusOf(level.id)" class="mt-1 inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
          <Clock class="h-3 w-3" aria-hidden="true" /> Pendiente de aprobación
        </span>
      </span>
    </label>
  </fieldset>
</template>
