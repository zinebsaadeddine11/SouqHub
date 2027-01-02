import { useEffect, useState } from 'react';
import { ArrowLeft, ArrowRight, Check, FileText, Lock, ShieldCheck } from 'lucide-react';
import { post, request } from './api';
import { downloadPrivate } from './DisputeThread';
import { useI18n } from './i18n';

type KycDoc = {
  id: number;
  document_type: 'identity_card' | 'business_registration' | 'rib_certificate' | 'other';
  original_name: string;
  mime_type: string;
  size_bytes: number;
  created_at: string;
};

type ApplicationEvent = {
  id: number;
  action: string;
  from_status: string | null;
  to_status: string;
  comment: string | null;
  actor_name: string | null;
  created_at: string;
};

type Application = {
  id: number;
  shop_name: string;
  status: 'draft' | 'pending' | 'changes_requested' | 'approved' | 'rejected';
  decision_reason: string | null;
  identity_full_name: string | null;
  identity_cin_masked: string | null;
  identity_phone: string | null;
  business_type: string | null;
  company_name: string | null;
  ice_number: string | null;
  rc_number: string | null;
  city: string | null;
  business_address: string | null;
  bank_name: string | null;
  bank_account_holder: string | null;
  rib_masked: string | null;
  rib_encrypted_present: boolean;
  terms_accepted: boolean;
  terms_version: string | null;
  terms_signed_name: string | null;
  terms_signed_at: string | null;
  terms_signature_hash: string | null;
  documents: KycDoc[];
  history: ApplicationEvent[];
};

export function SellerApplication() {
  const { t, statusLabel, formatDate } = useI18n();
  const [application, setApplication] = useState<Application | null>(null);
  const [termsVersion, setTermsVersion] = useState('2026-01-v1');
  const [step, setStep] = useState(1);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  // Form fields
  const [shopName, setShopName] = useState('');
  const [fullName, setFullName] = useState('');
  const [cinNumber, setCinNumber] = useState('');
  const [phone, setPhone] = useState('');
  const [businessType, setBusinessType] = useState('auto_entrepreneur');
  const [companyName, setCompanyName] = useState('');
  const [iceNumber, setIceNumber] = useState('');
  const [rcNumber, setRcNumber] = useState('');
  const [city, setCity] = useState('');
  const [businessAddress, setBusinessAddress] = useState('');
  const [bankName, setBankName] = useState('');
  const [bankHolder, setBankHolder] = useState('');
  const [rib, setRib] = useState('');
  const [termsAccepted, setTermsAccepted] = useState(false);
  const [signedName, setSignedName] = useState('');

  const hydrate = (app: Application | null) => {
    setApplication(app);
    if (!app) return;
    setShopName(app.shop_name || '');
    setFullName(app.identity_full_name || '');
    setPhone(app.identity_phone || '');
    setBusinessType(app.business_type || 'auto_entrepreneur');
    setCompanyName(app.company_name || '');
    setIceNumber(app.ice_number || '');
    setRcNumber(app.rc_number || '');
    setCity(app.city || '');
    setBusinessAddress(app.business_address || '');
    setBankName(app.bank_name || '');
    setBankHolder(app.bank_account_holder || '');
    setTermsAccepted(app.terms_accepted);
    setSignedName(app.terms_signed_name || app.identity_full_name || '');
  };

  const load = async () => {
    const data = await request<{ application: Application | null; terms_version?: string }>('/seller/application');
    if (data.terms_version) setTermsVersion(data.terms_version);
    hydrate(data.application);
  };

  useEffect(() => {
    let active = true;
    request<{ application: Application | null; terms_version?: string }>('/seller/application')
      .then((data) => {
        if (!active) return;
        if (data.terms_version) setTermsVersion(data.terms_version);
        hydrate(data.application);
      })
      .catch((e) => {
        if (active) setError(e instanceof Error ? e.message : 'Unable to load application.');
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  const saveDraftAndNext = async (nextStep: number) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const payload: Record<string, unknown> = {
        shop_name: shopName,
        identity_full_name: fullName || null,
        identity_phone: phone || null,
        business_type: businessType || null,
        company_name: companyName || null,
        ice_number: iceNumber || null,
        rc_number: rcNumber || null,
        city: city || null,
        business_address: businessAddress || null,
        bank_name: bankName || null,
        bank_account_holder: bankHolder || null,
      };
      if (cinNumber.trim()) payload.identity_cin_number = cinNumber.trim();
      if (rib.trim()) payload.rib = rib.trim();

      const res = await post<{ application: Application }>('/seller/onboarding/draft', payload);
      hydrate(res.application);
      setCinNumber('');
      setRib('');
      setStep(nextStep);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Unable to save step.');
    } finally {
      setBusy(false);
    }
  };

  const uploadDoc = async (docType: KycDoc['document_type'], file: File) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const form = new FormData();
      form.append('document_type', docType);
      form.append('file', file);
      if (shopName.trim()) form.append('shop_name', shopName.trim());
      const res = await request<{ application: Application }>('/seller/onboarding/documents', { method: 'POST', body: form });
      hydrate(res.application);
      setNotice(`${file.name} · ${t('onb.uploaded')}`);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Upload failed.');
    } finally {
      setBusy(false);
    }
  };

  const submitAll = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const payload: Record<string, unknown> = {
        shop_name: shopName,
        identity_full_name: fullName,
        identity_phone: phone,
        business_type: businessType,
        company_name: companyName || null,
        ice_number: iceNumber || null,
        rc_number: rcNumber || null,
        city,
        business_address: businessAddress,
        bank_name: bankName,
        bank_account_holder: bankHolder,
        terms_accepted: termsAccepted,
        terms_signed_name: signedName,
      };
      if (cinNumber.trim()) payload.identity_cin_number = cinNumber.trim();
      if (rib.trim()) payload.rib = rib.trim();
      const res = await post<{ application: Application }>('/seller/onboarding/submit', payload);
      hydrate(res.application);
      setNotice(statusLabel(res.application.status));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Submission failed.');
    } finally {
      setBusy(false);
    }
  };

  const hasDoc = (type: KycDoc['document_type']) => application?.documents?.find((d) => d.document_type === type);
  const canEdit = !application || ['draft', 'changes_requested', 'rejected'].includes(application.status);

  if (loading) {
    return (
      <section className="apply-box">
        <p>{t('detail.loading')}</p>
      </section>
    );
  }

  return (
    <section className="apply-box onboarding-box">
      <span className="eyebrow">{t('onb.eyebrow')}</span>
      <h2>{shopName || t('profile.become_seller')}</h2>

      {application && (
        <div className="onboarding-status-card">
          <div className="row">
            <strong>{application.shop_name}</strong>
            <span className="status">{statusLabel(application.status)}</span>
          </div>
          {application.decision_reason && <p className="onboarding-reason">{application.decision_reason}</p>}
          {application.status === 'changes_requested' && <p className="notice">{t('onb.resubmit_banner')}</p>}
          {application.rib_masked && (
            <small>
              <Lock size={12} /> {application.bank_name} · {application.rib_masked}
            </small>
          )}
          {application.terms_signature_hash && (
            <small>
              <ShieldCheck size={12} /> {application.terms_signed_name} · {application.terms_version} · {application.terms_signature_hash.slice(0, 16)}…
            </small>
          )}
        </div>
      )}

      {canEdit && (
        <>
          <div className="onboarding-steps" role="tablist" aria-label="Onboarding steps">
            {[1, 2, 3, 4, 5].map((n) => (
              <button
                key={n}
                type="button"
                className={`step-pill ${step === n ? 'active' : ''}`}
                onClick={() => setStep(n)}
              >
                <span>0{n}</span> {t(`onb.step_${n}`)}
              </button>
            ))}
          </div>

          {step === 1 && (
            <div className="onboarding-form">
              <label>
                {t('onb.shop_name')}
                <input required minLength={2} maxLength={120} value={shopName} onChange={(e) => setShopName(e.target.value)} />
              </label>
              <label>
                {t('onb.full_name')}
                <input required minLength={2} maxLength={150} value={fullName} onChange={(e) => setFullName(e.target.value)} />
              </label>
              <label>
                {t('onb.cin')}
                <input
                  value={cinNumber}
                  onChange={(e) => setCinNumber(e.target.value)}
                  placeholder={application?.identity_cin_masked || 'AB123456'}
                />
              </label>
              <label>
                {t('onb.phone')}
                <input type="tel" required value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="+212 6..." />
              </label>
              <div className="onboarding-nav">
                <button type="button" className="primary" disabled={busy || !shopName.trim()} onClick={() => void saveDraftAndNext(2)}>
                  {t('onb.save_draft')} <ArrowRight size={15} />
                </button>
              </div>
            </div>
          )}

          {step === 2 && (
            <div className="onboarding-form">
              <label>
                {t('onb.business_type')}
                <select value={businessType} onChange={(e) => setBusinessType(e.target.value)}>
                  <option value="auto_entrepreneur">Auto-entrepreneur</option>
                  <option value="sarl">SARL</option>
                  <option value="sa">SA</option>
                  <option value="cooperative">Coopérative</option>
                  <option value="individual">{t('onb.individual')}</option>
                </select>
              </label>
              <label>
                {t('onb.company_name')}
                <input value={companyName} onChange={(e) => setCompanyName(e.target.value)} />
              </label>
              <label>
                {t('onb.ice')}
                <input maxLength={15} value={iceNumber} onChange={(e) => setIceNumber(e.target.value)} placeholder="001234567000089" />
              </label>
              <label>
                {t('onb.rc')}
                <input value={rcNumber} onChange={(e) => setRcNumber(e.target.value)} />
              </label>
              <label>
                {t('checkout.city')}
                <input required value={city} onChange={(e) => setCity(e.target.value)} />
              </label>
              <label className="wide">
                {t('onb.business_address')}
                <textarea required value={businessAddress} onChange={(e) => setBusinessAddress(e.target.value)} />
              </label>
              <div className="onboarding-nav">
                <button type="button" className="checkout-link" onClick={() => setStep(1)}>
                  <ArrowLeft size={14} /> {t('onb.back_step')}
                </button>
                <button type="button" className="primary" disabled={busy} onClick={() => void saveDraftAndNext(3)}>
                  {t('onb.save_draft')} <ArrowRight size={15} />
                </button>
              </div>
            </div>
          )}

          {step === 3 && (
            <div className="onboarding-form">
              <label>
                {t('onb.bank_name')}
                <input required value={bankName} onChange={(e) => setBankName(e.target.value)} placeholder="Attijariwafa Bank, CIH, BMCE..." />
              </label>
              <label>
                {t('onb.bank_holder')}
                <input required value={bankHolder} onChange={(e) => setBankHolder(e.target.value)} />
              </label>
              <label className="wide">
                {t('onb.rib')}
                <input
                  value={rib}
                  onChange={(e) => setRib(e.target.value)}
                  placeholder={application?.rib_masked || '24 chiffres'}
                  inputMode="numeric"
                />
                {application?.rib_encrypted_present && <small>{t('onb.rib_saved')} ({application.rib_masked})</small>}
              </label>
              <div className="onboarding-nav">
                <button type="button" className="checkout-link" onClick={() => setStep(2)}>
                  <ArrowLeft size={14} /> {t('onb.back_step')}
                </button>
                <button type="button" className="primary" disabled={busy} onClick={() => void saveDraftAndNext(4)}>
                  {t('onb.save_draft')} <ArrowRight size={15} />
                </button>
              </div>
            </div>
          )}

          {step === 4 && (
            <div className="onboarding-form">
              {(['identity_card', 'rib_certificate', 'business_registration'] as const).map((docType) => {
                const existing = hasDoc(docType);
                const labelKey = docType === 'identity_card' ? 'onb.doc_cin' : docType === 'rib_certificate' ? 'onb.doc_rib' : 'onb.doc_rc';
                return (
                  <div className="kyc-upload-row wide" key={docType}>
                    <div>
                      <strong>{t(labelKey)}</strong>
                      {existing && (
                        <button
                          type="button"
                          className="link-action"
                          onClick={() => void downloadPrivate(`/seller/kyc-documents/${existing.id}`, existing.original_name)}
                        >
                          <FileText size={13} /> {existing.original_name}
                        </button>
                      )}
                    </div>
                    <input
                      type="file"
                      accept=".pdf,.jpg,.jpeg,.png,.webp"
                      disabled={busy}
                      onChange={(e) => {
                        const file = e.target.files?.[0];
                        if (file) void uploadDoc(docType, file);
                      }}
                    />
                  </div>
                );
              })}
              <div className="onboarding-nav">
                <button type="button" className="checkout-link" onClick={() => setStep(3)}>
                  <ArrowLeft size={14} /> {t('onb.back_step')}
                </button>
                <button type="button" className="primary" disabled={busy} onClick={() => setStep(5)}>
                  {t('onb.step_5')} <ArrowRight size={15} />
                </button>
              </div>
            </div>
          )}

          {step === 5 && (
            <form className="onboarding-form" onSubmit={submitAll}>
              <div className="terms-box wide">
                <strong>
                  {t('onb.terms_title')} ({termsVersion})
                </strong>
                <p>{t('onb.terms_text')}</p>
              </div>
              <label className="terms-check wide">
                <input type="checkbox" checked={termsAccepted} onChange={(e) => setTermsAccepted(e.target.checked)} required />
                <span>{t('onb.terms_accept')}</span>
              </label>
              <label className="wide">
                {t('onb.sign_name')}
                <input required minLength={2} value={signedName} onChange={(e) => setSignedName(e.target.value)} />
              </label>
              <div className="onboarding-nav wide">
                <button type="button" className="checkout-link" onClick={() => setStep(4)}>
                  <ArrowLeft size={14} /> {t('onb.back_step')}
                </button>
                <button className="primary" disabled={busy || !termsAccepted}>
                  <Check size={15} /> {t('onb.submit')}
                </button>
              </div>
            </form>
          )}
        </>
      )}

      {notice && (
        <p className="notice" role="status">
          {notice}
        </p>
      )}
      {error && (
        <p className="checkout-error" role="alert">
          {error}
        </p>
      )}

      {application && application.history && application.history.length > 0 && (
        <div className="onboarding-history">
          <h3>{t('onb.history_title')}</h3>
          <ul>
            {application.history.map((ev) => {
              const isSigComment = ev.comment && /Dossier (?:KYC )?(?:initialisé|complet signé électroniquement|envoyé et signé électroniquement)/i.test(ev.comment);
              const displayComment = isSigComment ? t('ws.dossier_event_signed') : ev.comment;
              return (
                <li key={ev.id}>
                  <div>
                    <strong>{statusLabel(ev.to_status)}</strong> · <small>{ev.actor_name || 'Système'}</small> ·{' '}
                    <small>{formatDate(ev.created_at)}</small>
                  </div>
                  {displayComment && (
                    <p title={isSigComment && application.terms_signature_hash ? `Signature : ${application.terms_signature_hash}` : undefined}>
                      {displayComment}
                    </p>
                  )}
                </li>
              );
            })}
          </ul>
        </div>
      )}
    </section>
  );
}
