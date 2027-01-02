import { useEffect, useState } from 'react';
import { post, request, token } from './api';
import { useI18n } from './i18n';

type Review = { id: number; rating: number; body: string; seller_reply: string | null; author: string; product_name?: string };
type ReviewPage = {
  data: Review[];
  current_page: number;
  last_page: number;
  product_rating?: { total: number; average: number | string | null };
  seller_rating?: { total: number; average: number | string | null };
};
type Report = { id: number; product_name: string; body: string; reason: string; rating: number };

export function ReviewForm({ lineId }: { lineId: number }) {
  const { t } = useI18n();
  const [open, setOpen] = useState(false);
  const [rating, setRating] = useState('5');
  const [body, setBody] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setBusy(true);
      setMessage('');
      await post(`/lines/${lineId}/reviews`, { rating: Number(rating), body });
      setMessage('Merci, votre avis a été publié.');
      setOpen(false);
    } catch (e) {
      setMessage(e instanceof Error ? e.message : 'Unable to post review.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="review-form-wrap">
      <button className="link-action" type="button" onClick={() => setOpen(!open)}>
        {t('reviews.leave')} ↗
      </button>
      {open && (
        <form className="review-form" onSubmit={submit}>
          <label>
            {t('reviews.rating')}
            <select value={rating} onChange={(e) => setRating(e.target.value)}>
              {[5, 4, 3, 2, 1].map((n) => (
                <option key={n} value={n}>
                  {n} {t('collection.of')} 5
                </option>
              ))}
            </select>
          </label>
          <label>
            {t('reviews.body')}
            <textarea minLength={3} maxLength={2000} required value={body} onChange={(e) => setBody(e.target.value)} />
          </label>
          <button className="primary" disabled={busy}>
            {t('reviews.publish')}
          </button>
        </form>
      )}
      {message && <small role="status">{message}</small>}
    </div>
  );
}

function ReviewItem({ review, seller, readOnly, onUpdate }: { review: Review; seller: boolean; readOnly: boolean; onUpdate: () => void }) {
  const { t } = useI18n();
  const [reply, setReply] = useState(review.seller_reply || '');
  const [reason, setReason] = useState('');
  const [reporting, setReporting] = useState(false);
  const [message, setMessage] = useState('');

  const submit = async (path: string, body: unknown) => {
    try {
      setMessage('');
      await post(path, body);
      setMessage(path.endsWith('/reply') ? 'Réponse enregistrée.' : 'Signalement envoyé.');
      setReporting(false);
      onUpdate();
    } catch (e) {
      setMessage(e instanceof Error ? e.message : 'Une erreur est survenue.');
    }
  };

  return (
    <article className="review-item">
      <div className="review-top">
        <strong>{review.product_name || review.author}</strong>
        <span>
          {review.rating} {t('collection.of')} 5
        </span>
      </div>
      {review.product_name && <small>{review.author}</small>}
      <p>{review.body}</p>
      {review.seller_reply && (
        <blockquote>
          <strong>{t('reviews.seller_reply')}</strong>
          <br />
          {review.seller_reply}
        </blockquote>
      )}
      {seller ? (
        <form
          className="review-form"
          onSubmit={(e) => {
            e.preventDefault();
            void submit(`/reviews/${review.id}/reply`, { reply });
          }}
        >
          <label>
            {t('reviews.seller_reply')}
            <textarea value={reply} minLength={3} maxLength={2000} required onChange={(e) => setReply(e.target.value)} />
          </label>
          <button className="link-action">Enregistrer la réponse ↗</button>
        </form>
      ) : (
        !readOnly && token() && (
          <>
            <button className="link-action" onClick={() => setReporting(!reporting)}>
              {t('reviews.report')}
            </button>
            {reporting && (
              <form
                className="review-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  void submit(`/reviews/${review.id}/report`, { reason });
                }}
              >
                <label>
                  Motif
                  <textarea value={reason} required minLength={3} maxLength={500} onChange={(e) => setReason(e.target.value)} />
                </label>
                <button className="link-action">Envoyer le signalement ↗</button>
              </form>
            )}
          </>
        )
      )}
      {message && <small role="status">{message}</small>}
    </article>
  );
}

export function Reviews({ variantId, seller = false, readOnly = false }: { variantId?: number; seller?: boolean; readOnly?: boolean }) {
  const { t } = useI18n();
  const [page, setPage] = useState(1);
  const [data, setData] = useState<ReviewPage | null>(null);
  const [error, setError] = useState('');
  const [revision, setRevision] = useState(0);

  useEffect(() => {
    let active = true;
    setError('');
    const path = seller ? `/seller/reviews?page=${page}` : `/variants/${variantId}/reviews?page=${page}`;
    request<ReviewPage>(path)
      .then((result) => {
        if (active) setData(result);
      })
      .catch((e) => {
        if (active) setError(e instanceof Error ? e.message : 'Impossible de charger les avis.');
      });
    return () => {
      active = false;
    };
  }, [variantId, seller, page, revision]);

  return (
    <div className="reviews-list">
      {!seller && data?.product_rating && data.product_rating.total > 0 && (
        <p className="rating-summary">
          <strong>
            {Number(data.product_rating.average).toFixed(1)} {t('collection.of')} 5
          </strong>{' '}
          · {data.product_rating.total}
          {data.seller_rating && data.seller_rating.total > 0 && (
            <>
              {' '}
              · {Number(data.seller_rating.average).toFixed(1)} {t('collection.of')} 5
            </>
          )}
        </p>
      )}
      {error && <p role="alert">{error}</p>}
      {data?.data.length === 0 && <p>{t('reviews.none')}</p>}
      {data?.data.map((review) => (
        <ReviewItem key={review.id} review={review} seller={seller} readOnly={readOnly} onUpdate={() => setRevision((r) => r + 1)} />
      ))}
      {data && data.last_page > 1 && (
        <div className="pagination">
          <button disabled={page === 1} onClick={() => setPage(page - 1)}>
            ← {t('collection.prev')}
          </button>
          <span>
            {page} · {data.last_page}
          </span>
          <button disabled={page >= data.last_page} onClick={() => setPage(page + 1)}>
            {t('collection.next')} →
          </button>
        </div>
      )}
    </div>
  );
}

export function ReviewModeration() {
  const { t } = useI18n();
  const [reports, setReports] = useState<Report[]>([]);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const load = () =>
    request<{ data: Report[] }>('/admin/review-reports')
      .then((result) => setReports(result.data))
      .catch((e) => setError(e instanceof Error ? e.message : 'Impossible de charger les signalements.'));

  useEffect(() => {
    void load();
  }, []);

  const decide = async (id: number, decision: 'hide' | 'dismiss') => {
    try {
      setBusy(true);
      setError('');
      await post(`/admin/review-reports/${id}/resolve`, { decision });
      setMessage('Signalement traité.');
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Action impossible.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <section>
      <h2>
        {t('reviews.moderation_title_1')} <em>{t('reviews.moderation_title_2')}</em>
      </h2>
      {error && <p role="alert">{error}</p>}
      {message && <p role="status">{message}</p>}
      {reports.length === 0 && !error && <p>{t('reviews.no_reports')}</p>}
      {reports.map((report) => (
        <article className="review-item" key={report.id}>
          <strong>
            {report.product_name} · {report.rating} {t('collection.of')} 5
          </strong>
          <p>{report.body}</p>
          <small>Motif : {report.reason}</small>
          <div className="action-row">
            <button disabled={busy} onClick={() => void decide(report.id, 'hide')}>
              {t('reviews.hide')} ↗
            </button>
            <button disabled={busy} onClick={() => void decide(report.id, 'dismiss')}>
              {t('reviews.dismiss')} ↗
            </button>
          </div>
        </article>
      ))}
    </section>
  );
}
