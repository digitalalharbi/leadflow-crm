import { useState, type FormEvent } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Check, Copy, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ApiError, apiPost } from '@/lib/api'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { CURRENCIES, TIMEZONES } from '@/lib/locales'
import { Button, ChoiceSelect, Input, Modal, PageHeader } from '@/components/ui'
import { Tabs } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { OrganizationsBoard } from '@/components/platform/OrganizationsBoard'
import { BusinessOverview } from '@/components/platform/BusinessOverview'
import { ServiceCentre } from '@/components/platform/ServiceCentre'
import { UsageBoard } from '@/components/platform/UsageBoard'
import { PlansManager } from '@/components/platform/PlansManager'
import { PlatformApps } from '@/components/platform/PlatformApps'
import { PlatformSettings } from '@/components/platform/PlatformSettings'
import { PlatformAuditList, SupportSessions } from '@/components/platform/SupportAndAudit'
import { QueueBoard } from '@/components/platform/QueueBoard'
import { WslaSamplesBoard } from '@/components/platform/WslaSamplesBoard'
import { PlatformSecurity } from '@/components/platform/PlatformSecurity'
import { TenantDetail } from '@/components/platform/TenantDetail'
import { Hint } from '@/components/boards/Hint'

/*
 * Everything a client's identity is made of, set here once. Onboarding a
 * customer is this form and nothing else — no code change, no migration, no
 * deploy. The tenant's admin can change any of it later in their own settings.
 */
const EMPTY_FORM = {
  company_name: '',
  system_name: '',
  subdomain: '',
  logo_url: '',
  primary_color: '#1D5E52',
  locale: 'ar',
  currency: 'SAR',
  timezone: 'Asia/Riyadh',
  admin_name: '',
  admin_email: '',
  activity: 'real_estate',
}

const SECTIONS = ['companies', 'services', 'usage', 'business', 'plans', 'apps', 'settings', 'support', 'audit', 'security', 'queues'] as const
type Section = (typeof SECTIONS)[number]

/** Each section is an address of its own (`/platform/plans`), so it can be linked, bookmarked and reached with Back. */
export function PlatformPage() {
  const { t } = useTranslation()
  const params = useParams<{ section?: string; id?: string }>()
  const navigate = useNavigate()
  const section: Section = (SECTIONS as readonly string[]).includes(params.section ?? '') ? (params.section as Section) : 'companies'
  const tenantId = params.id
  const setSection = (next: Section) => navigate(next === 'companies' ? '/platform' : `/platform/${next}`)
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [open, setOpen] = useState(false)
  const [form, setForm] = useState(EMPTY_FORM)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [created, setCreated] = useState<{ url: string; secret: string; setupLink: string | null } | null>(null)

  const create = useMutation({
    mutationFn: () =>
      apiPost<{ webhook: { url: string; secret: string }; admin: { setup_link?: string | null } }>('/super-admin/tenants', {
        ...form,
        system_name: form.system_name || undefined,
        subdomain: form.subdomain || undefined,
        logo_url: form.logo_url || undefined,
      }),
    onSuccess: (result) => {
      setOpen(false)
      setForm(EMPTY_FORM)
      setCreated({ url: result.webhook.url, secret: result.webhook.secret, setupLink: result.admin.setup_link ?? null })
      void queryClient.invalidateQueries({ queryKey: ['platform-tenants'] })
      void queryClient.invalidateQueries({ queryKey: ['platform-org-board'] })
      void queryClient.invalidateQueries({ queryKey: ['platform-stats'] })
      toast(t('superAdmin.created'), 'success')
    },
    onError: (caught) => {
      if (caught instanceof ApiError && caught.status === 422 && caught.errors) {
        const next: Record<string, string> = {}
        for (const [field, messages] of Object.entries(caught.errors)) {
          if (messages[0]) next[field] = messages[0]
        }
        setFieldErrors(next)
      } else {
        toast(translateError(caught), 'error')
      }
    },
  })

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    setFieldErrors({})
    create.mutate()
  }

  return (
    <>
      <PageHeader
        title={t('superAdmin.title')}
        subtitle={t('superAdmin.subtitle')}
        actions={section === 'companies' && !tenantId ? (
          <Button icon={<Plus className="size-4" />} onClick={() => setOpen(true)}>
            {t('superAdmin.createTenant')}
          </Button>
        ) : undefined}
      />

      <div className="mb-4">
        <Tabs dense testId="platform-tabs" value={section} onChange={setSection} items={SECTIONS.map((key) => ({ key, label: t(`platformAdmin.sections.${key}`) }))} />
      </div>

      {section === 'services' && <ServiceCentre />}
      {section === 'usage' && <UsageBoard />}
      {section === 'business' && <BusinessOverview />}
      {section === 'plans' && <PlansManager />}
      {section === 'apps' && <PlatformApps />}
      {section === 'settings' && <PlatformSettings />}
      {section === 'support' && <SupportSessions />}
      {section === 'audit' && <PlatformAuditList />}
      {section === 'security' && <PlatformSecurity />}
      {section === 'queues' && (<><QueueBoard /><WslaSamplesBoard /></>)}

      {section === 'companies' && !tenantId && (
        <div className="space-y-3">
          <BusinessOverview compact />
          <OrganizationsBoard onOpen={(tenant) => navigate(`/platform/companies/${tenant.id}`)} />
        </div>
      )}
      {section === 'companies' && tenantId && <TenantDetail tenantId={tenantId} />}

      <Modal
        open={open}
        onClose={() => setOpen(false)}
        title={t('superAdmin.createTenant')}
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
            <Button type="submit" form="tenant-form" loading={create.isPending}>{t('common.create')}</Button>
          </>
        }
      >
        <form id="tenant-form" onSubmit={handleSubmit} className="space-y-4" noValidate>
          <Input
            required
            label={t('superAdmin.companyName')}
            value={form.company_name}
            error={fieldErrors.company_name}
            onChange={(e) => setForm((prev) => ({ ...prev, company_name: e.target.value }))}
          />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              label={t('superAdmin.systemName')}
              hint={t('common.optional')}
              value={form.system_name}
              onChange={(e) => setForm((prev) => ({ ...prev, system_name: e.target.value }))}
            />
            <Input
              dir="ltr"
              label={t('superAdmin.subdomain')}
              hint={t('common.optional')}
              value={form.subdomain}
              error={fieldErrors.subdomain}
              onChange={(e) =>
                setForm((prev) => ({ ...prev, subdomain: e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, '') }))
              }
            />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              dir="ltr"
              type="url"
              label={t('superAdmin.logoUrl')}
              hint={t('common.optional')}
              placeholder="https://"
              value={form.logo_url}
              error={fieldErrors.logo_url}
              onChange={(e) => setForm((prev) => ({ ...prev, logo_url: e.target.value }))}
            />
            {/* A colour picker alone hides the value; the operator usually has a
                brand hex to paste, so show both and keep them in step. */}
            <div>
              <label className="mb-1.5 block text-sm font-medium text-[var(--color-ink)]">
                {t('superAdmin.primaryColor')}
              </label>
              <div className="flex items-center gap-2">
                <input
                  type="color"
                  aria-label={t('superAdmin.primaryColor')}
                  className="h-10 w-12 shrink-0 cursor-pointer rounded-[var(--radius-control)] border border-[var(--color-border)] bg-[var(--color-surface)] p-1"
                  value={form.primary_color}
                  onChange={(e) => setForm((prev) => ({ ...prev, primary_color: e.target.value }))}
                />
                <Input
                  dir="ltr"
                  className="flex-1"
                  value={form.primary_color}
                  error={fieldErrors.primary_color}
                  onChange={(e) => setForm((prev) => ({ ...prev, primary_color: e.target.value }))}
                />
              </div>
            </div>
          </div>

          <div className="space-y-1">
            <p className="t-caption">{t('platformAdmin.activity.label')}</p>
            <OptionChips
              label={t('platformAdmin.activity.label')}
              testId="tenant-activity"
              value={form.activity}
              onChange={(key) => setForm((prev) => ({ ...prev, activity: key }))}
              options={[{ key: 'real_estate', label: t('platformAdmin.activity.real_estate') }, { key: 'general', label: t('platformAdmin.activity.general') }]}
            />
          </div>

          <div className="grid gap-4 sm:grid-cols-3">
            <div className="space-y-1">
              <p className="t-caption">{t('settings.language')}</p>
              <OptionChips
                label={t('settings.language')}
                testId="tenant-locale"
                value={form.locale}
                onChange={(key) => setForm((prev) => ({ ...prev, locale: key }))}
                options={[{ key: 'ar', label: 'العربية' }, { key: 'en', label: 'English' }]}
              />
            </div>
            <ChoiceSelect
              label={t('settings.currency')}
              value={form.currency}
              data-testid="tenant-currency"
              onChange={(e) => setForm((prev) => ({ ...prev, currency: e.target.value }))}
            >
              {CURRENCIES.map((code) => (
                <option key={code} value={code}>
                  {code}
                </option>
              ))}
            </ChoiceSelect>
            <ChoiceSelect
              label={t('settings.timezone')}
              value={form.timezone}
              data-testid="tenant-timezone"
              onChange={(e) => setForm((prev) => ({ ...prev, timezone: e.target.value }))}
            >
              {TIMEZONES.map((zone) => (
                <option key={zone} value={zone}>
                  {zone}
                </option>
              ))}
            </ChoiceSelect>
          </div>

          <Input
            required
            label={t('superAdmin.adminName')}
            value={form.admin_name}
            error={fieldErrors.admin_name}
            onChange={(e) => setForm((prev) => ({ ...prev, admin_name: e.target.value }))}
          />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              required
              dir="ltr"
              type="email"
              label={t('superAdmin.adminEmail')}
              value={form.admin_email}
              error={fieldErrors.admin_email}
              onChange={(e) => setForm((prev) => ({ ...prev, admin_email: e.target.value }))}
            />
            <p className="t-caption self-end" data-testid="owner-setup-note">{t('platformAdmin.ownerSetupNote')}</p>
          </div>
        </form>
      </Modal>

      {/* Hand the operator the inbound endpoint immediately after provisioning. */}
      <Modal
        open={Boolean(created)}
        onClose={() => setCreated(null)}
        title={t('superAdmin.webhookReady')}
        description={t('integrations.secretOnce')}
        footer={<Button onClick={() => setCreated(null)}>{t('common.close')}</Button>}
      >
        <div className="space-y-3">
          <CopyField label={t('integrations.webhookUrl')} value={created?.url ?? ''} />
          <CopyField label={t('integrations.webhookSecret')} value={created?.secret ?? ''} />
          {created?.setupLink && (
            <>
              <CopyField label={t('account.manualLinkTitle')} value={created.setupLink} hint={t('account.manualLinkNote')} />
            </>
          )}
        </div>
      </Modal>
    </>
  )
}

function CopyField({ label, value, hint }: { label: string; value: string; hint?: string }) {
  const { t } = useTranslation()
  const [copied, setCopied] = useState(false)

  return (
    <div>
      <p className="mb-1.5 flex items-center gap-1 text-[0.9375rem] font-medium">{label}{hint && <Hint text={hint} />}</p>
      <div className="flex items-center gap-2">
        <code
          dir="ltr"
          className="min-w-0 flex-1 truncate rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2 text-[0.875rem]"
        >
          {value}
        </code>
        <button
          type="button"
          aria-label={copied ? t('common.copied') : t('common.copy')}
          onClick={() => {
            void navigator.clipboard.writeText(value)
            setCopied(true)
            setTimeout(() => setCopied(false), 1800)
          }}
          className="grid size-8 shrink-0 place-items-center rounded-[var(--radius-control)] border border-[var(--color-border)] text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-sunken)]"
        >
          {copied ? <Check className="size-4 text-[var(--color-status-won)]" aria-hidden /> : <Copy className="size-4" aria-hidden />}
        </button>
      </div>
    </div>
  )
}
