import { useEffect, useState } from 'react';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import { imageSource, request } from './api';
import { Reviews } from './Reviews';
import { useI18n } from './i18n';

type Detail = {
  id: number;
  name: string;
  maker: string;
  category: string;
  price_centimes: number;
  image: string | null;
  description: string | null;
  sku: string;
  stock_physical: number;
  stock_reserved: number;
};
type CartProduct = { id: number; name: string; maker: string; category: string; price: number; image: string };

export function ProductDetail({
  id,
  go,
  add,
  canShop = true,
  readOnly = false,
}: {
  id: number;
  go: (path: string) => void;
  add: (product: CartProduct, button: HTMLButtonElement) => void;
  canShop?: boolean;
  readOnly?: boolean;
}) {
  const { t, money } = useI18n();
  const [item, setItem] = useState<Detail | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    setItem(null);
    setError('');
    request<Detail>(`/variants/${id}`)
      .then((result) => {
        if (active) setItem(result);
      })
      .catch((e) => {
        if (active) setError(e instanceof Error ? e.message : 'Unable to load product.');
      });
    return () => {
      active = false;
    };
  }, [id]);

  if (error) {
    return (
      <main className="simple-page">
        <p role="alert">{error}</p>
        <button className="primary" onClick={() => go('/')}>
          {t('detail.back')}
        </button>
      </main>
    );
  }
  if (!item) {
    return (
      <main className="simple-page">
        <p>{t('detail.loading')}</p>
      </main>
    );
  }

  const available = item.stock_physical - item.stock_reserved;
  const image = imageSource(item.image);

  return (
    <main className="product-detail">
      <button className="product-back" onClick={() => go('/')}>
        <ArrowLeft size={15} /> {t('detail.back')}
      </button>
      <div className="detail-grid">
        <div className="detail-image">
          <img src={image} alt={item.name} />
        </div>
        <div className="detail-copy">
          <span className="eyebrow">
            {item.category} — {item.maker}
          </span>
          <h1>{item.name}</h1>
          <strong className="detail-price">{money(item.price_centimes)}</strong>
          <p>{item.description || t('detail.default_desc')}</p>
          <p className="detail-stock">{available > 0 ? t('detail.available') : t('detail.unavailable')}</p>
          {canShop && (
            <button
              className="primary detail-add"
              disabled={available <= 0}
              onClick={(e) => add({ id: item.id, name: item.name, maker: item.maker, category: item.category, price: item.price_centimes, image }, e.currentTarget)}
            >
              {t('collection.add_to_bag')} <ArrowRight size={17} />
            </button>
          )}
          <small>
            {t('detail.ref')} {item.sku}
          </small>
        </div>
      </div>
      <section className="detail-reviews">
        <span className="eyebrow">{t('detail.reviews_eyebrow')}</span>
        <h2>
          {t('detail.reviews_title_1')} <em>{t('detail.reviews_title_2')}</em>
        </h2>
        <Reviews variantId={item.id} readOnly={readOnly} />
      </section>
    </main>
  );
}
