import { ref, useRuntimeConfig, useCookie } from '#imports'

/**
 * Shared report generate+download logic — extracted from reports.vue so
 * any page (e.g. finance.vue's budget-report button) can trigger the same
 * flow without duplicating the fetch()+blob+<a download> dance.
 *
 * Generation is synchronous today: ReportController::generate() calls
 * ReportGenerationService::generate() inline (no queue dispatch), so the
 * Report returned by POST .../reports/generate is already 'generated' or
 * 'failed' by the time the response arrives — no pending-state polling needed.
 */
export function useReportDownload() {
  const downloading = ref(false)
  const error = ref('')

  const downloadReport = async (report: { id: number; title?: string; status?: string }) => {
    if (!report || report.status !== 'generated') return
    const config = useRuntimeConfig()
    const token = useCookie('auth_token')
    const res = await fetch(`${config.public.apiBase}/v1/reports/${report.id}/download`, {
      headers: { Authorization: `Bearer ${token.value}` },
    })
    if (!res.ok) return
    const blob = await res.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = report.title || 'rapport'
    a.click()
    URL.revokeObjectURL(url)
  }

  const generateAndDownload = async (
    projectId: number,
    options: { type: string; format?: 'pdf' | 'excel'; title?: string }
  ) => {
    error.value = ''
    downloading.value = true
    try {
      const res = await apiFetch(`/v1/projects/${projectId}/reports/generate`, {
        method: 'POST',
        body: { type: options.type, format: options.format || 'pdf', title: options.title },
      })
      const report = res.data
      if (report?.status !== 'generated') {
        error.value = 'La génération du rapport a échoué.'
        return
      }
      await downloadReport(report)
    } catch (e: any) {
      error.value = e?.data?.message || 'Erreur lors de la génération du rapport.'
    } finally {
      downloading.value = false
    }
  }

  return { downloading, error, downloadReport, generateAndDownload }
}
