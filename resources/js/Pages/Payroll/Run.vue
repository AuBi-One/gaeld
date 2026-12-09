<script setup>
import { ref, computed, watch } from 'vue'
import AppLayout from '@/Components/AppLayout.vue'
import Card from '@/Components/UI/Card.vue'
import CardHeader from '@/Components/UI/CardHeader.vue'
import CardTitle from '@/Components/UI/CardTitle.vue'
import CardContent from '@/Components/UI/CardContent.vue'
import Button from '@/Components/UI/Button.vue'
import Badge from '@/Components/UI/Badge.vue'
import FormSelect from '@/Components/UI/FormSelect.vue'
import { useTranslations } from '@/lib/useTranslations'
import { useFormatters } from '@/lib/useFormatters'
import { useClosedFiscalYear } from '@/lib/useClosedFiscalYear'
import ClosedYearBanner from '@/Components/UI/ClosedYearBanner.vue'
import { Check, ChevronRight, Download } from 'lucide-vue-next'
import { postDownload } from '@/lib/postDownload'
import FormInput from '@/Components/UI/FormInput.vue'

const { t } = useTranslations()
const { intlMonthName, formatCurrency, formatDate } = useFormatters()

const props = defineProps({
  employees: { type: Array, default: () => [] },
  fiscalYears: { type: Array, default: () => [] },
  // Organization's usual payday (day of the month), or null for the month's last day.
  defaultPayday: { type: [Number, String], default: null },
  withholdingTaxEnabled: { type: Boolean, default: false },
  // { [employeeId]: [{ id, date, label, amount }] } from the reimbursement source
  reimbursementItems: { type: Object, default: () => ({}) },
  // The month after the last salary slip, else the current month: { month, year }.
  defaultPeriod: { type: Object, default: null },
  // Accounts the salary payment file can be paid from (empty: the user may not see bank accounts).
  bankAccounts: { type: Array, default: () => [] },
  // { [employeeId]: [{ id, period: 'YYYY-MM' }] } posted months a slip of this run can correct.
  correctableSlips: { type: Object, default: () => ({}) },
})

// Items dated after the salary month are not offered (they cannot be paid with it).
function itemsFor(employeeId) {
  const end = periodEnd.value
  return (props.reimbursementItems?.[employeeId] ?? []).filter(item => !item.date || item.date <= end)
}

// Step state: 1=Select, 2=Preview, 3=Generate, 4=Post, 5=Pay (posted: payment file)
const step = ref(1)
const payBankAccountId = ref(props.bankAccounts[0]?.id ?? '')
const payExecutionDate = ref('')
const payDownloaded = ref(false)
const bankAccountOptions = computed(() => props.bankAccounts.map(ba => ({ value: ba.id, label: `${ba.name} — ${ba.iban}` })))
// On reaching the pay step: the payday of the run (else the month's last day), never in the past.
watch(step, value => {
  if (value !== 5) return
  const now = new Date()
  const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
  const payday = postingDate.value || periodEnd.value
  payExecutionDate.value = payday > today ? payday : today
})
function downloadPaymentFile() {
  postDownload('/payments/outgoing/salaries/download', {
    bank_account_id: payBankAccountId.value,
    execution_date: payExecutionDate.value,
    salary_slip_ids: generatedSlipIds.value,
  })
  payDownloaded.value = true
}
const selectedEmployeeIds = ref([])
const adjustments = ref(Object.fromEntries(
  props.employees.map(employee => [employee.id, {
    unpaid_leave_days: 0,
    reimbursement_amount: '0.00',
    // Nothing is ticked by default: tick the claims to pay with this salary.
    reimbursement_item_ids: [],
    // Earlier posted months to correct on this salary (amounts computed by the server).
    correct_slip_ids: [],
  }])
))

// Corrections of earlier months: the month picked per employee and the proposal fetched for it.
const correctionPick = ref({})
const correctionLines = ref({})
const correctionLoading = ref(false)
function periodLabelOf(period) {
  const [y, m] = period.split('-')
  return `${intlMonthName(Number(m) - 1)} ${y}`
}
async function loadCorrection(employeeId) {
  const slipId = correctionPick.value[employeeId]
  if (!slipId) return
  correctionLoading.value = true
  try {
    const response = await fetch(`/payroll/salary-slips/${slipId}/correction`, { headers: { Accept: 'application/json' } })
    const data = await response.json()
    correctionLines.value = { ...correctionLines.value, [slipId]: response.ok ? data.lines : [] }
    if (!response.ok) errorMessage.value = data.message || t('payroll_post_error')
  } finally {
    correctionLoading.value = false
  }
}
function toggleCorrection(employeeId, slipId) {
  const adjustment = adjustmentFor(employeeId)
  adjustment.correct_slip_ids = adjustment.correct_slip_ids.includes(slipId)
    ? adjustment.correct_slip_ids.filter(id => id !== slipId)
    : [...adjustment.correct_slip_ids, slipId]
}

function toggleItem(employeeId, itemId) {
  const adjustment = adjustmentFor(employeeId)
  adjustment.reimbursement_item_ids = adjustment.reimbursement_item_ids.includes(itemId)
    ? adjustment.reimbursement_item_ids.filter(id => id !== itemId)
    : [...adjustment.reimbursement_item_ids, itemId]
}

function allItemsSelected(employeeId) {
  const selected = adjustmentFor(employeeId).reimbursement_item_ids
  return itemsFor(employeeId).every(item => selected.includes(item.id))
}

function toggleAllItems(employeeId) {
  adjustmentFor(employeeId).reimbursement_item_ids = allItemsSelected(employeeId)
    ? []
    : itemsFor(employeeId).map(item => item.id)
}

function selectedItemsTotal(employeeId) {
  const selected = adjustmentFor(employeeId).reimbursement_item_ids
  return itemsFor(employeeId)
    .filter(item => selected.includes(item.id))
    .reduce((sum, item) => sum + Number(item.amount), 0)
}
const month = ref(String(props.defaultPeriod?.month ?? new Date().getMonth() + 1))
const year = ref(String(props.defaultPeriod?.year ?? new Date().getFullYear()))
const periodLabel = computed(() => `${intlMonthName(Number(month.value) - 1)} ${year.value}`)

// Last day of the selected month, YYYY-MM-DD
const periodEnd = computed(() => {
  const last = new Date(Date.UTC(Number(year.value), Number(month.value), 0))
  return last.toISOString().slice(0, 10)
})
// Changing the month drops ticked items that are no longer offered.
watch([month, year], () => {
  for (const [employeeId, adjustment] of Object.entries(adjustments.value)) {
    const offered = new Set(itemsFor(employeeId).map(item => item.id))
    adjustment.reimbursement_item_ids = adjustment.reimbursement_item_ids.filter(id => offered.has(id))
  }
})
// The date the run's entries are posted on (the payday), within the payroll
// month; prefilled with the organization's payday.
const postingDate = ref('')
const periodStart = computed(() => `${periodEnd.value.slice(0, 8)}01`)
watch([month, year], () => {
  const payday = Number.parseInt(props.defaultPayday, 10)
  if (!Number.isFinite(payday)) {
    postingDate.value = ''
    return
  }
  const candidate = `${periodEnd.value.slice(0, 8)}${String(payday).padStart(2, '0')}`
  postingDate.value = candidate > periodEnd.value ? periodEnd.value : candidate
}, { immediate: true })

const preview = ref([])
const generatedSlipIds = ref([])
const generating = ref(false)
const previewing = ref(false)
const posting = ref(false)

const payrollPeriodEnd = computed(() => {
  const periodYear = Number.parseInt(year.value, 10)
  const periodMonth = Number.parseInt(month.value, 10)

  if (!Number.isFinite(periodYear) || !Number.isFinite(periodMonth)) return null

  return new Date(Date.UTC(periodYear, periodMonth, 0)).toISOString().slice(0, 10)
})

const { isClosed: isYearClosed, closedYear } = useClosedFiscalYear(payrollPeriodEnd)
const errorMessage = ref('')

function setRequestError(payload, fallback) {
  const fieldErrors = Object.values(payload?.errors ?? {}).flat().filter(Boolean)
  errorMessage.value = fieldErrors.length > 0
    ? fieldErrors.join(' ')
    : payload?.message || fallback
}

const monthOptions = computed(() =>
  Array.from({ length: 12 }, (_, i) => ({
    value: String(i + 1),
    label: intlMonthName(i),
  }))
)

const yearOptions = computed(() =>
  props.fiscalYears.length
    ? props.fiscalYears.map(y => ({ value: String(y), label: String(y) }))
    : Array.from({ length: 3 }, (_, i) => {
        const v = new Date().getFullYear() - i
        return { value: String(v), label: String(v) }
      })
)

const steps = computed(() => [
  { n: 1, label: t('payroll_step_select') },
  { n: 2, label: t('payroll_step_preview') },
  { n: 3, label: t('payroll_step_generate') },
  { n: 4, label: t('payroll_step_post') },
  { n: 5, label: t('payroll_step_pay') },
])

function toggleEmployee(id) {
  if (selectedEmployeeIds.value.includes(id)) {
    selectedEmployeeIds.value = selectedEmployeeIds.value.filter(e => e !== id)
  } else {
    selectedEmployeeIds.value.push(id)
  }
}

function toggleAll() {
  if (selectedEmployeeIds.value.length === props.employees.length) {
    selectedEmployeeIds.value = []
  } else {
    selectedEmployeeIds.value = props.employees.map(e => e.id)
  }
}

function adjustmentFor(employeeId) {
  return adjustments.value[employeeId]
}

function adjustmentPayload() {
  return selectedEmployeeIds.value.map(employeeId => {
    const adjustment = adjustmentFor(employeeId)

    return {
      employee_id: employeeId,
      unpaid_leave_days: Number(adjustment?.unpaid_leave_days) || 0,
      reimbursement_amount: adjustment?.reimbursement_amount || '0.00',
      reimbursement_item_ids: adjustment?.reimbursement_item_ids ?? [],
      correct_slip_ids: adjustment?.correct_slip_ids ?? [],
    }
  })
}

async function goToPreview() {
  previewing.value = true
  errorMessage.value = ''

  try {
    const response = await fetch('/payroll/run/preview', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
      },
      body: JSON.stringify({
        employee_ids: selectedEmployeeIds.value,
        month: month.value,
        year: year.value,
        adjustments: adjustmentPayload(),
      }),
    })

    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      setRequestError(err, t('payroll_generate_error'))
      return
    }

    const data = await response.json()
    const employeesById = new Map(props.employees.map(employee => [employee.id, employee]))

    preview.value = (data.data ?? []).map(slip => {
      const employee = employeesById.get(slip.employee_id) ?? {}
      const deductions = slip.deductions ?? {}

      return {
        ...employee,
        id: slip.employee_id,
        gross_salary: slip.gross_salary,
        social_charges_employee: deductions.total_employee ?? '0.00',
        social_charges_employer: deductions.total_employer ?? '0.00',
        base_salary: deductions.base_salary ?? slip.gross_salary,
        thirteenth_salary: deductions.thirteenth_salary ?? '0.00',
        unpaid_leave_amount: deductions.unpaid_leave_amount ?? '0.00',
        reimbursement_amount: deductions.reimbursement_amount ?? '0.00',
        source_tax: deductions.source_tax ?? '0.00',
        net: slip.net_salary,
      }
    })
    step.value = 2
  } catch {
    errorMessage.value = t('payroll_generate_error')
  } finally {
    previewing.value = false
  }
}

async function generateSlips() {
  generating.value = true
  errorMessage.value = ''
  try {
    const response = await fetch('/payroll/run', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
      },
      body: JSON.stringify({
        employee_ids: selectedEmployeeIds.value,
        month: month.value,
        year: year.value,
        posting_date: postingDate.value || null,
        adjustments: adjustmentPayload(),
      }),
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      setRequestError(err, t('payroll_generate_error'))
      return
    }
    const data = await response.json()
    generatedSlipIds.value = data.slip_ids ?? []
    step.value = 3
  } catch {
    errorMessage.value = t('payroll_generate_error')
  } finally {
    generating.value = false
  }
}

async function postSlips() {
  posting.value = true
  errorMessage.value = ''
  try {
    const csrfToken = document.querySelector('meta[name=csrf-token]')?.content ?? ''
    for (const slipId of generatedSlipIds.value) {
      const response = await fetch(`/payroll/salary-slips/${slipId}/post`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': csrfToken,
        },
      })
      if (!response.ok) {
        const err = await response.json().catch(() => ({}))
        errorMessage.value = err.message || t('payroll_post_error')
        return
      }
    }
    step.value = 5
  } catch {
    errorMessage.value = t('payroll_post_error')
  } finally {
    posting.value = false
  }
}
</script>

<template>
  <AppLayout :title="t('run_payroll')" help-page="payroll">
    <p v-if="errorMessage" class="mb-4 text-sm text-[hsl(var(--destructive))]">{{ errorMessage }}</p>

    <ClosedYearBanner v-if="isYearClosed" :year="closedYear" />

    <!-- Step indicator -->
    <nav class="mb-8">
      <ol class="flex flex-wrap items-center gap-y-2">
        <li
          v-for="(s, idx) in steps"
          :key="s.n"
          class="flex items-center"
        >
          <div class="flex items-center gap-2">
            <span
              :class="[
                'flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold',
                step > s.n ? 'bg-[hsl(var(--primary))] text-white' :
                step === s.n ? 'bg-[hsl(var(--primary))] text-white' :
                'bg-[hsl(var(--muted))] text-[hsl(var(--muted-foreground))]',
              ]"
            >
              <Check v-if="step > s.n" class="h-4 w-4" />
              <span v-else>{{ s.n }}</span>
            </span>
            <span
              :class="[
                'text-sm font-medium hidden sm:inline',
                step === s.n ? 'text-[hsl(var(--foreground))]' : 'text-[hsl(var(--muted-foreground))]',
              ]"
            >{{ s.label }}</span>
          </div>
          <ChevronRight v-if="idx < steps.length - 1" class="mx-2 h-4 w-4 shrink-0 text-[hsl(var(--muted-foreground))] sm:mx-3" />
        </li>
      </ol>
    </nav>

    <!-- Step 1: Select employees + period -->
    <Card v-if="step === 1">
      <CardHeader>
        <CardTitle>{{ t('payroll_step_select') }}</CardTitle>
      </CardHeader>
      <CardContent class="space-y-6">
        <div class="flex flex-wrap gap-4">
          <FormSelect id="month" v-model="month" :label="t('month')" :options="monthOptions" required class="w-full sm:w-40" />
          <FormSelect id="year" v-model="year" :label="t('year')" :options="yearOptions" required class="w-full sm:w-28" />
          <label class="w-full text-sm font-medium sm:w-48">
            {{ t('payroll_posting_date') }}
            <input
              id="posting_date"
              v-model="postingDate"
              type="date"
              :min="periodStart"
              :max="periodEnd"
              class="mt-1 flex h-10 w-full rounded-md border border-[hsl(var(--input))] bg-transparent px-3 text-sm font-normal sm:h-9"
            />
          </label>
        </div>
        <p class="-mt-3 text-xs text-[hsl(var(--muted-foreground))]">{{ t('payroll_posting_date_hint') }}</p>

        <div>
          <div class="mb-3 flex items-center justify-between">
            <p class="text-sm font-medium">{{ t('select_employees') }}</p>
            <button class="text-xs text-[hsl(var(--primary))] hover:underline" @click="toggleAll">
              {{ selectedEmployeeIds.length === employees.length ? t('deselect_all') : t('select_all') }}
            </button>
          </div>
          <div class="space-y-2">
            <label
              v-for="emp in employees"
              :key="emp.id"
              class="flex cursor-pointer items-center gap-3 rounded-lg border border-[hsl(var(--border))] p-3 hover:bg-[hsl(var(--accent))]"
              :class="{ 'border-[hsl(var(--primary))] bg-[hsl(var(--accent))]': selectedEmployeeIds.includes(emp.id) }"
            >
              <input
                type="checkbox"
                :checked="selectedEmployeeIds.includes(emp.id)"
                class="h-4 w-4 accent-[hsl(var(--primary))]"
                @change="toggleEmployee(emp.id)"
              />
              <div class="flex-1">
                <p class="font-medium text-sm">{{ emp.first_name }} {{ emp.last_name }}</p>
                <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ emp.position }} — {{ formatCurrency(emp.gross_salary) }}{{ t('per_month') }}</p>
              </div>
            </label>
          </div>
        </div>

        <div v-if="selectedEmployeeIds.length" class="space-y-3 border-t border-[hsl(var(--border))] pt-5">
          <div>
            <p class="text-sm font-medium">{{ t('payroll_adjustments') }}</p>
            <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('payroll_adjustments_desc') }}</p>
          </div>
          <div
            v-for="emp in employees.filter(employee => selectedEmployeeIds.includes(employee.id))"
            :key="emp.id"
            class="grid grid-cols-1 gap-3 rounded-lg border border-[hsl(var(--border))] p-3 sm:grid-cols-[1fr_10rem_10rem] sm:items-end"
          >
            <p class="text-sm font-medium">{{ emp.first_name }} {{ emp.last_name }}</p>
            <label class="text-xs text-[hsl(var(--muted-foreground))]">
              {{ t('unpaid_leave_days') }}
              <input
                v-model.number="adjustmentFor(emp.id).unpaid_leave_days"
                type="number"
                min="0"
                max="31"
                class="mt-1 flex h-9 w-full rounded-md border border-[hsl(var(--input))] bg-transparent px-2 text-sm text-[hsl(var(--foreground))]"
              />
            </label>
            <label class="text-xs text-[hsl(var(--muted-foreground))]">
              {{ itemsFor(emp.id).length ? t('reimbursement_amount_other') : t('reimbursement_amount') }}
              <input
                v-model="adjustmentFor(emp.id).reimbursement_amount"
                type="number"
                min="0"
                step="0.01"
                class="mt-1 flex h-9 w-full rounded-md border border-[hsl(var(--input))] bg-transparent px-2 text-sm text-[hsl(var(--foreground))]"
              />
            </label>
            <div v-if="itemsFor(emp.id).length" class="space-y-2 sm:col-span-3">
              <div class="flex items-baseline justify-between gap-3">
                <p class="text-xs font-medium">{{ t('reimbursement_items') }}</p>
                <p class="font-mono text-xs">{{ formatCurrency(selectedItemsTotal(emp.id)) }}</p>
              </div>
              <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('reimbursement_items_desc') }}</p>
              <label class="flex cursor-pointer items-center gap-3 rounded-md border-b border-[hsl(var(--border))] px-2 py-1.5 text-xs font-medium">
                <input
                  type="checkbox"
                  :checked="allItemsSelected(emp.id)"
                  class="h-4 w-4 accent-[hsl(var(--primary))]"
                  @change="toggleAllItems(emp.id)"
                />
                {{ allItemsSelected(emp.id) ? t('deselect_all') : t('select_all') }}
              </label>
              <label
                v-for="item in itemsFor(emp.id)"
                :key="item.id"
                class="flex cursor-pointer items-center gap-3 rounded-md px-2 py-1.5 text-sm hover:bg-[hsl(var(--accent))]"
              >
                <input
                  type="checkbox"
                  :checked="adjustmentFor(emp.id).reimbursement_item_ids.includes(item.id)"
                  class="h-4 w-4 accent-[hsl(var(--primary))]"
                  @change="toggleItem(emp.id, item.id)"
                />
                <span class="w-24 shrink-0 text-xs text-[hsl(var(--muted-foreground))]">{{ formatDate(item.date) }}</span>
                <span class="flex-1 truncate">{{ item.label }}</span>
                <span class="font-mono">{{ formatCurrency(item.amount) }}</span>
              </label>
            </div>
            <div v-if="correctableSlips[emp.id]?.length" class="space-y-2 sm:col-span-3">
              <p class="text-xs font-medium">{{ t('payroll_correction_title') }}</p>
              <p class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('payroll_correction_desc') }}</p>
              <div class="flex flex-wrap items-end gap-2">
                <select v-model="correctionPick[emp.id]" class="h-9 rounded-md border border-[hsl(var(--input))] bg-transparent px-2 text-sm" :aria-label="t('payroll_correction_month')">
                  <option :value="undefined">{{ t('payroll_correction_month') }}</option>
                  <option v-for="s in correctableSlips[emp.id]" :key="s.id" :value="s.id">{{ periodLabelOf(s.period) }}</option>
                </select>
                <Button size="sm" variant="outline" :disabled="!correctionPick[emp.id] || correctionLoading" @click="loadCorrection(emp.id)">{{ t('payroll_correction_compute') }}</Button>
              </div>
              <template v-for="s in correctableSlips[emp.id]" :key="'c' + s.id">
                <div v-if="correctionLines[s.id]" class="rounded-md border border-[hsl(var(--border))] p-2">
                  <p v-if="!correctionLines[s.id].length" class="text-xs text-[hsl(var(--muted-foreground))]">{{ t('payroll_correction_none', { period: periodLabelOf(s.period) }) }}</p>
                  <template v-else>
                    <table class="w-full text-xs">
                      <thead class="text-[hsl(var(--muted-foreground))]">
                        <tr><th class="text-left">{{ periodLabelOf(s.period) }}</th><th class="text-right">{{ t('payroll_correction_was') }}</th><th class="text-right">{{ t('payroll_correction_should') }}</th><th class="text-right">{{ t('payroll_correction_already') }}</th><th class="text-right">{{ t('payroll_correction_amount') }}</th></tr>
                      </thead>
                      <tbody>
                        <tr v-for="line in correctionLines[s.id]" :key="line.code">
                          <td>{{ line.name }}</td>
                          <td class="text-right font-mono">{{ formatCurrency(line.old) }}</td>
                          <td class="text-right font-mono">{{ formatCurrency(line.new) }}</td>
                          <td class="text-right font-mono">{{ formatCurrency(line.already) }}</td>
                          <td class="text-right font-mono">{{ formatCurrency(line.amount) }}</td>
                        </tr>
                      </tbody>
                    </table>
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                      <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" class="h-4 w-4 accent-[hsl(var(--primary))]" :checked="adjustmentFor(emp.id).correct_slip_ids.includes(s.id)" @change="toggleCorrection(emp.id, s.id)" />
                        {{ t('payroll_correction_apply') }}
                      </label>
                      <a :href="`/payroll/salary-slips/${s.id}/corrected-pdf?inline=1`" target="_blank" class="text-xs text-[hsl(var(--primary))] hover:underline">{{ t('payroll_corrected_statement_title') }}</a>
                    </div>
                  </template>
                </div>
              </template>
            </div>
          </div>
        </div>

        <div class="flex justify-end">
          <Button :disabled="!selectedEmployeeIds.length || previewing" @click="goToPreview">
            {{ t('preview') }}
            <ChevronRight class="ml-2 h-4 w-4" />
          </Button>
        </div>
      </CardContent>
    </Card>

    <!-- Step 2: Preview -->
    <Card v-else-if="step === 2">
      <CardHeader>
        <CardTitle>{{ t('payroll_step_preview') }} – {{ periodLabel }}</CardTitle>
      </CardHeader>
      <CardContent>
        <div class="overflow-x-auto">
          <table class="min-w-[980px] w-full text-sm">
            <thead>
              <tr class="border-b border-[hsl(var(--border))] text-[hsl(var(--muted-foreground))]">
                <th class="min-w-[10rem] whitespace-nowrap px-3 pb-2 text-left font-medium">{{ t('employee') }}</th>
                <th class="min-w-[8rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('gross_salary') }}</th>
                <th class="min-w-[8rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('thirteenth_salary') }}</th>
                <th class="min-w-[10rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('unpaid_leave') }}</th>
                <th class="min-w-[13rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('expense_reimbursement') }}</th>
                <th class="min-w-[8rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('employer_share') }}</th>
                <th class="min-w-[8rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('employee_share') }}</th>
                <th v-if="withholdingTaxEnabled" class="min-w-[8rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('withholding_tax') }}</th>
                <th class="min-w-[8rem] whitespace-nowrap px-3 pb-2 text-right font-medium">{{ t('net_salary') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-[hsl(var(--border))]">
              <tr v-for="emp in preview" :key="emp.id">
                <td class="whitespace-nowrap px-3 py-2.5">{{ emp.first_name }} {{ emp.last_name }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono">{{ formatCurrency(emp.gross_salary) }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono">{{ formatCurrency(emp.thirteenth_salary) }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-red-600">{{ formatCurrency(-emp.unpaid_leave_amount) }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-green-700 dark:text-green-400">{{ formatCurrency(emp.reimbursement_amount) }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono">{{ formatCurrency(emp.social_charges_employer) }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-red-600">{{ formatCurrency(-emp.social_charges_employee) }}</td>
                <td v-if="withholdingTaxEnabled" class="whitespace-nowrap px-3 py-2.5 text-right font-mono text-red-600">{{ formatCurrency(-emp.source_tax) }}</td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono font-bold text-green-700 dark:text-green-400">{{ formatCurrency(emp.net) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="mt-6 flex justify-between">
          <Button variant="outline" @click="step = 1">{{ t('back') }}</Button>
          <Button :disabled="generating || isYearClosed" :title="isYearClosed ? t('fiscal_year_closed_action_disabled') : undefined" @click="generateSlips">
            {{ generating ? t('generating') + '…' : t('payroll_step_generate') }}
          </Button>
        </div>
      </CardContent>
    </Card>

    <!-- Step 3: Generated — ready to post -->
    <Card v-else-if="step === 3">
      <CardHeader>
        <CardTitle>{{ t('payroll_slips_generated') }} – {{ periodLabel }}</CardTitle>
      </CardHeader>
      <CardContent class="space-y-4">
        <p class="text-sm text-[hsl(var(--muted-foreground))]">
          {{ t('payroll_generated_count', { count: generatedSlipIds.length }) }}
        </p>
        <div class="flex gap-3">
          <Button :disabled="posting || isYearClosed" :title="isYearClosed ? t('fiscal_year_closed_action_disabled') : undefined" @click="postSlips">
            {{ posting ? t('posting') + '…' : t('payroll_step_post') }}
          </Button>
          <Button variant="outline" as="a" href="/payroll/salary-slips">
            {{ t('view_salary_slips') }}
          </Button>
        </div>
      </CardContent>
    </Card>

    <!-- Step 5: Posted — pay -->
    <Card v-else>
      <CardHeader>
        <CardTitle>{{ t('payroll_step_pay') }} – {{ periodLabel }}</CardTitle>
      </CardHeader>
      <CardContent class="space-y-4">
        <div class="flex items-center gap-3">
          <div class="flex h-10 w-10 items-center justify-center rounded-full bg-green-100 dark:bg-green-900">
            <Check class="h-5 w-5 text-green-600 dark:text-green-400" />
          </div>
          <p class="text-sm">{{ t('payroll_pay_desc') }}</p>
        </div>
        <p v-if="!bankAccounts.length" class="text-sm text-[hsl(var(--muted-foreground))]">{{ t('payroll_pay_no_bank') }}</p>
        <div v-else class="grid gap-4 sm:grid-cols-2">
          <FormSelect id="pay_bank_account_id" v-model="payBankAccountId" :label="t('debtor_account')" :options="bankAccountOptions" />
          <FormInput id="pay_execution_date" v-model="payExecutionDate" type="date" :label="t('execution_date')" />
        </div>
        <p v-if="payDownloaded" class="rounded bg-green-50 p-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">{{ t('payroll_pay_downloaded') }}</p>
        <div class="flex flex-wrap gap-3">
          <Button v-if="bankAccounts.length" :disabled="payDownloaded || !payExecutionDate" @click="downloadPaymentFile">
            <Download class="mr-2 h-4 w-4" />
            {{ t('download_salary_file') }}
          </Button>
          <Button variant="outline" as="a" href="/payroll/salary-slips">{{ t('view_salary_slips') }}</Button>
          <Button variant="outline" @click="step = 1; selectedEmployeeIds = []; generatedSlipIds = []; payDownloaded = false">
            {{ t('run_another') }}
          </Button>
        </div>
      </CardContent>
    </Card>
  </AppLayout>
</template>
