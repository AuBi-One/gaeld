<script setup>
// An employee's contributions on a date: the rate set's lines, with the employee's own values
// (a rate or a fixed monthly amount, from/to a date) where they differ.
import { router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import Button from '@/Components/UI/Button.vue'
import Badge from '@/Components/UI/Badge.vue'
import FormInput from '@/Components/UI/FormInput.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'

const props = defineProps({
  employeeId: { type: String, required: true },
  date: { type: String, required: true },
  profile: { type: Object, required: true },
  history: { type: Array, default: () => [] },
  codes: { type: Object, default: () => ({}) },
  canEdit: { type: Boolean, default: false },
})

const { t } = useTranslations()
const { formatDate, formatCurrency } = useFormatters()

const shownDate = ref(props.date)
function showDate() {
  router.get(`/payroll/employees/${props.employeeId}`, { date: shownDate.value }, { preserveScroll: true, preserveState: true })
}

const codeOptions = computed(() => Object.entries(props.codes).map(([code, name]) => ({ value: code, label: `${name} (${code})` })))
const methodOptions = [
  { value: 'rate', label: t('employee_deduction_rate_method_rate') },
  { value: 'amount', label: t('employee_deduction_rate_method_amount') },
]

const editingId = ref(null)
// Values run in whole months (payroll takes the value valid on the 1st).
const firstOfMonth = props.date ? `${props.date.slice(0, 8)}01` : ''
const form = useForm({ code: '', method: 'rate', rate: '', amount: '', date_from: firstOfMonth, date_to: '', note: '' })

function startNew(code = '') {
  editingId.value = null
  form.reset()
  form.clearErrors()
  form.code = code
  form.date_from = firstOfMonth
}
function startEdit(value) {
  editingId.value = value.id
  form.clearErrors()
  Object.assign(form, {
    code: value.code, method: value.amount !== null ? 'amount' : 'rate', rate: value.rate ?? '', amount: value.amount ?? '',
    date_from: value.date_from, date_to: value.date_to ?? '', note: value.note ?? '',
  })
}
function save() {
  const options = { preserveScroll: true, onSuccess: () => startNew() }
  if (editingId.value) form.put(`/payroll/employee-deduction-rates/${editingId.value}`, options)
  else form.post(`/payroll/employees/${props.employeeId}/deduction-rates`, options)
}
function remove(value) {
  if (!window.confirm(t('employee_deduction_rate_delete_confirm'))) return
  router.delete(`/payroll/employee-deduction-rates/${value.id}`, { preserveScroll: true })
}

function ownLabel(own) {
  return own.amount !== null ? formatCurrency(Number(own.amount), 'CHF') + ' ' + t('contribution_profile_per_month') : `${Number(own.rate).toFixed(2)} %`
}
function period(v) {
  return `${formatDate(v.date_from)} → ${v.date_to ? formatDate(v.date_to) : t('deduction_rate_set_open_ended')}`
}
</script>

<template>
  <Card>
    <CardHeader>
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <CardTitle>{{ t('contribution_profile') }}</CardTitle>
          <p class="mt-1 text-xs text-[hsl(var(--muted-foreground))]">
            {{ profile.set_code ? t('contribution_profile_set', { code: profile.set_code, title: profile.set_title }) : t('contribution_profile_no_set') }}
          </p>
        </div>
        <div class="flex items-end gap-2">
          <FormInput id="profile_date" v-model="shownDate" type="date" :label="t('contribution_profile_on')" />
          <Button variant="outline" size="sm" @click="showDate">{{ t('contribution_profile_show') }}</Button>
        </div>
      </div>
    </CardHeader>
    <CardContent class="space-y-6">
      <table class="w-full text-sm">
        <thead class="text-left text-xs uppercase text-[hsl(var(--muted-foreground))]">
          <tr>
            <th class="pb-2">{{ t('deduction_rate_name_placeholder') }}</th>
            <th class="pb-2">{{ t('contribution_profile_side') }}</th>
            <th class="pb-2 text-right">{{ t('contribution_profile_set_value') }}</th>
            <th class="pb-2 text-right">{{ t('contribution_profile_applied') }}</th>
            <th v-if="canEdit" class="pb-2" />
          </tr>
        </thead>
        <tbody class="divide-y divide-[hsl(var(--border))]">
          <tr v-for="line in profile.lines" :key="line.code">
            <td class="py-2">{{ line.name }}</td>
            <td class="py-2">{{ line.type === 'employee' ? t('deduction_rate_employee') : t('deduction_rate_employer') }}</td>
            <td class="py-2 text-right font-mono" :class="line.own ? 'text-[hsl(var(--muted-foreground))] line-through' : ''">{{ Number(line.set_rate).toFixed(2) }} %</td>
            <td class="py-2 text-right font-mono">
              <template v-if="line.own">
                {{ ownLabel(line.own) }}
                <Badge variant="outline" class="ml-1 text-[10px]">{{ t('contribution_profile_own') }}</Badge>
              </template>
              <template v-else>{{ Number(line.set_rate).toFixed(2) }} %</template>
            </td>
            <td v-if="canEdit" class="py-2 text-right">
              <Button size="sm" variant="outline" @click="line.own ? startEdit(history.find(h => h.id === line.own.id)) : startNew(line.code)">
                {{ line.own ? t('edit') : t('contribution_profile_set_own') }}
              </Button>
            </td>
          </tr>
        </tbody>
      </table>

      <div v-if="history.length">
        <h3 class="mb-2 text-sm font-semibold">{{ t('contribution_profile_history') }}</h3>
        <table class="w-full text-sm">
          <tbody class="divide-y divide-[hsl(var(--border))]">
            <tr v-for="v in history" :key="v.id">
              <td class="py-2">{{ codes[v.code] ?? v.code }}</td>
              <td class="py-2 font-mono">{{ ownLabel(v) }}</td>
              <td class="py-2 text-[hsl(var(--muted-foreground))]">{{ period(v) }}</td>
              <td class="py-2 text-xs text-[hsl(var(--muted-foreground))]">{{ v.note }}</td>
              <td v-if="canEdit" class="py-2 text-right whitespace-nowrap">
                <Button size="sm" variant="outline" class="mr-1" @click="startEdit(v)">{{ t('edit') }}</Button>
                <Button size="sm" variant="outline" @click="remove(v)">{{ t('delete') }}</Button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <form v-if="canEdit" class="space-y-3 rounded border border-[hsl(var(--border))] p-4" @submit.prevent="save">
        <h3 class="text-sm font-semibold">{{ editingId ? t('contribution_profile_edit_value') : t('contribution_profile_new_value') }}</h3>
        <div class="grid gap-3 sm:grid-cols-3">
          <FormSelect id="own_code" v-model="form.code" :label="t('deduction_rate_name_placeholder')" :options="[{ value: '', label: '—' }, ...codeOptions]" :error="form.errors.code" />
          <FormSelect id="own_method" v-model="form.method" :label="t('employee_deduction_rate_method')" :options="methodOptions" :error="form.errors.method" />
          <FormInput v-if="form.method === 'rate'" id="own_rate" v-model="form.rate" type="number" step="0.0001" min="0" :label="t('employee_deduction_rate_rate')" :error="form.errors.rate" />
          <FormInput v-else id="own_amount" v-model="form.amount" type="number" step="0.01" min="0" :label="t('employee_deduction_rate_amount')" :error="form.errors.amount" />
          <FormInput id="own_from" v-model="form.date_from" type="date" :label="t('contribution_profile_from')" :error="form.errors.date_from" />
          <FormInput id="own_to" v-model="form.date_to" type="date" :label="t('deduction_rate_set_to_optional')" :error="form.errors.date_to" />
          <FormInput id="own_note" v-model="form.note" :label="t('contribution_profile_note')" :error="form.errors.note" />
        </div>
        <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('contribution_profile_new_hint') }}</p>
        <div class="flex gap-2">
          <Button type="submit" :disabled="form.processing || !form.code">{{ t('save') }}</Button>
          <Button v-if="editingId" type="button" variant="outline" @click="startNew()">{{ t('cancel') }}</Button>
        </div>
      </form>
    </CardContent>
  </Card>
</template>
