import { useEffect, useMemo, useRef, useState } from 'react';
import { ArrowLeft, ArrowRight, Check, CreditCard, MapPin, Package, ShieldCheck } from 'lucide-react';
import { imageSource, post, request } from './api';
import { useI18n } from './i18n';

type CartItem = { id: number };
type Address = { id: number; full_name: string; phone: string; address_line: string; city: string; postal_code: string | null; is_default: boolean };
type Line = { variant_id: number; name: string; image: string | null; quantity: number; unit_price_centimes: number; total_centimes: number };
type Preview = {
  sellers: { seller_id: number; seller_name: string; shipping_centimes: number | null; items: Line[] }[];
  subtotal_centimes: number;
  shipping_centimes: number | null;
  total_centimes: number | null;
  checkout_available: boolean;
  payment_driver: string | null;
  payment_methods: string[];
};
type CheckoutResponse = {
  id: number;
  total_centimes: number;
  idempotent_replay: boolean;
  payment: {
    driver: string;
    adapter: string;
    method: string;
    reference: string;
    status: string;
    requires_3ds: boolean;
  } | null;
};

const emptyAddress = { full_name: '', phone: '', address_line: '', city: '', postal_code: '' };

function newIdempotencyKey() {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto
    ? crypto.randomUUID()
    : `sbx-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export function Checkout({
  cart,
  signedIn,
  loadingSession,
  signIn,
  editCart,
  onClearCart,
  go,
}: {
  cart: CartItem[];
  signedIn: boolean;
  loadingSession: boolean;
  signIn: () => void;
  editCart: () => void;
  onClearCart: () => void;
  go: (path: string) => void;
}) {
  const { t, money } = useI18n();
  const [preview, setPreview] = useState<Preview | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [addresses, setAddresses] = useState<Address[]>([]);
  const [addressId, setAddressId] = useState<number | null>(null);
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [address, setAddress] = useState(emptyAddress);
  const [addressError, setAddressError] = useState('');
  const [saving, setSaving] = useState(false);
  const [paymentMethod, setPaymentMethod] = useState<'sandbox_card' | 'cod'>('sandbox_card');
  const [placing, setPlacing] = useState(false);
  const [pendingOrder, setPendingOrder] = useState<CheckoutResponse | null>(null);
  const [completedOrder, setCompletedOrder] = useState<{ id: number; reference: string; method: string } | null>(null);
  const [confirming3ds, setConfirming3ds] = useState(false);
  const idempotencyKey = useRef<string>(newIdempotencyKey());

  const items = useMemo(() => {
    const quantities = new Map<number, number>();
    for (const item of cart) {
      if (Number.isInteger(item.id) && item.id > 0) quantities.set(item.id, (quantities.get(item.id) || 0) + 1);
    }
    return [...quantities].map(([variant_id, quantity]) => ({ variant_id, quantity }));
  }, [cart]);

  useEffect(() => {
    idempotencyKey.current = newIdempotencyKey();
  }, [items]);

  useEffect(() => {
    let active = true;
    if (!items.length) {
      setPreview(null);
      setLoading(false);
      return;
    }
    setLoading(true);
    setError('');
    post<Preview>('/checkout/preview', { items })
      .then((data) => {
        if (active) setPreview(data);
      })
      .catch((e) => {
        if (active) {
          setPreview(null);
          setError(e instanceof Error ? e.message : 'Unable to prepare summary.');
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [items]);

  useEffect(() => {
    let active = true;
    if (!signedIn) {
      setAddresses([]);
      setAddressId(null);
      return;
    }
    request<Address[]>('/addresses')
      .then((rows) => {
        if (active) {
          setAddresses(rows);
          setAddressId((current) =>
            rows.some((a) => a.id === current) ? current : rows.find((a) => a.is_default)?.id ?? rows[0]?.id ?? null
          );
        }
      })
      .catch((e) => {
        if (active) setAddressError(e instanceof Error ? e.message : 'Unable to load addresses.');
      });
    return () => {
      active = false;
    };
  }, [signedIn]);

  const saveAddress = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setSaving(true);
      setAddressError('');
      const id = editingId ?? (await post<{ id: number }>('/addresses', address)).id;
      if (editingId !== null) await request(`/addresses/${editingId}`, { method: 'PATCH', body: JSON.stringify(address) });
      const rows = await request<Address[]>('/addresses');
      setAddresses(rows);
      setAddressId(id);
      setAddress(emptyAddress);
      setEditingId(null);
      setFormOpen(false);
    } catch (e) {
      setAddressError(e instanceof Error ? e.message : 'Unable to save address.');
    } finally {
      setSaving(false);
    }
  };

  const placeOrder = async () => {
    if (!signedIn) {
      signIn();
      return;
    }
    if (!addressId) {
      setError(t('checkout.need_address'));
      return;
    }
    if (placing) return;
    try {
      setPlacing(true);
      setError('');
      const created = await post<CheckoutResponse>(
        '/checkout',
        {
          items,
          address_id: addressId,
          payment_method: paymentMethod,
          idempotency_key: idempotencyKey.current,
        },
        { 'Idempotency-Key': idempotencyKey.current }
      );

      if (created.payment?.requires_3ds) {
        setPendingOrder(created);
      } else {
        setCompletedOrder({
          id: created.id,
          reference: created.payment?.reference || `ORD-${created.id}`,
          method: paymentMethod,
        });
        onClearCart();
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Checkout failed.');
    } finally {
      setPlacing(false);
    }
  };

  const resolve3ds = async (outcome: 'authorized' | 'failed') => {
    if (!pendingOrder || confirming3ds) return;
    try {
      setConfirming3ds(true);
      setError('');
      const res = await post<{ status: string; order_id: number; reference: string }>(
        `/payments/sandbox/${pendingOrder.id}/confirm`,
        { outcome }
      );
      if (res.status === 'failed') {
        setPendingOrder(null);
        idempotencyKey.current = newIdempotencyKey();
        setError(t('checkout.failed_msg'));
      } else {
        setPendingOrder(null);
        setCompletedOrder({
          id: pendingOrder.id,
          reference: res.reference || pendingOrder.payment?.reference || `ORD-${pendingOrder.id}`,
          method: 'sandbox_card',
        });
        onClearCart();
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : '3DS confirmation failed.');
    } finally {
      setConfirming3ds(false);
    }
  };

  const selected = addresses.find((a) => a.id === addressId);

  if (completedOrder) {
    return (
      <main className="checkout-page">
        <div className="checkout-header">
          <span className="eyebrow">{t('checkout.eyebrow')}</span>
          <h1>{t('checkout.confirmed_title')}</h1>
        </div>
        <div className="checkout-empty">
          <p>
            <strong>#{completedOrder.id}</strong> · {completedOrder.reference}
          </p>
          <p>{t('checkout.confirmed_desc')}</p>
          <div className="action-row">
            <button className="primary" onClick={() => go('/orders')}>
              {t('checkout.view_orders')} <ArrowRight size={16} />
            </button>
            <button className="checkout-link" onClick={() => go('/')}>
              {t('checkout.back')}
            </button>
          </div>
        </div>
      </main>
    );
  }

  return (
    <main className="checkout-page">
      <div className="checkout-header">
        <button className="checkout-back" onClick={() => go('/')}>
          <ArrowLeft size={15} /> {t('checkout.back')}
        </button>
        <span className="eyebrow">{t('checkout.eyebrow')}</span>
        <h1>
          {t('checkout.title_1')}
          <br />
          {t('checkout.title_2')}
        </h1>
      </div>

      {items.length === 0 ? (
        <div className="checkout-empty">
          <p>{t('checkout.empty')}</p>
          <button className="primary" onClick={() => go('/')}>
            {t('story.cta')} <ArrowRight size={16} />
          </button>
        </div>
      ) : (
        <div className="checkout-layout">
          <div className="checkout-main">
            <section className="checkout-panel">
              <div className="checkout-panel-head">
                <h2>
                  <MapPin size={18} /> {t('checkout.address_title')}
                </h2>
              </div>
              {loadingSession ? (
                <p>{t('profile.checking')}</p>
              ) : !signedIn ? (
                <div className="checkout-info">
                  <p>{t('checkout.signin_prompt')}</p>
                  <button className="checkout-link" onClick={signIn}>
                    {t('checkout.signin_google')} <ArrowRight size={14} />
                  </button>
                </div>
              ) : (
                <div className="checkout-info">
                  {selected && (
                    <div className="address-selected">
                      <strong>{selected.full_name}</strong>
                      <span>
                        {selected.address_line}, {selected.city}
                        {selected.postal_code ? ` ${selected.postal_code}` : ''}
                      </span>
                      <span>{selected.phone}</span>
                    </div>
                  )}
                  {addresses.length > 1 && (
                    <label className="checkout-label">
                      {t('checkout.choose_address')}
                      <select value={addressId ?? ''} onChange={(e) => setAddressId(Number(e.target.value))}>
                        {addresses.map((a) => (
                          <option key={a.id} value={a.id}>
                            {a.full_name} — {a.city}, {a.address_line}
                          </option>
                        ))}
                      </select>
                    </label>
                  )}
                  <div className="address-actions">
                    {selected && !formOpen && (
                      <button
                        className="checkout-link"
                        onClick={() => {
                          setEditingId(selected.id);
                          setAddress({
                            full_name: selected.full_name,
                            phone: selected.phone,
                            address_line: selected.address_line,
                            city: selected.city,
                            postal_code: selected.postal_code || '',
                          });
                          setFormOpen(true);
                        }}
                      >
                        {t('checkout.edit_address')}
                      </button>
                    )}
                    <button
                      className="checkout-link"
                      onClick={() => {
                        setEditingId(null);
                        setAddress(emptyAddress);
                        setFormOpen(!formOpen);
                      }}
                    >
                      {formOpen ? t('checkout.cancel') : addresses.length ? t('checkout.add_another_address') : t('checkout.add_address')}{' '}
                      <ArrowRight size={14} />
                    </button>
                  </div>
                  {formOpen && (
                    <form className="address-form" onSubmit={saveAddress}>
                      <label>
                        {t('checkout.full_name')}
                        <input required maxLength={120} value={address.full_name} onChange={(e) => setAddress({ ...address, full_name: e.target.value })} />
                      </label>
                      <label>
                        {t('checkout.phone')}
                        <input type="tel" required maxLength={30} value={address.phone} onChange={(e) => setAddress({ ...address, phone: e.target.value })} />
                      </label>
                      <label className="wide">
                        {t('checkout.address_line')}
                        <input required maxLength={255} value={address.address_line} onChange={(e) => setAddress({ ...address, address_line: e.target.value })} />
                      </label>
                      <label>
                        {t('checkout.city')}
                        <input required maxLength={100} value={address.city} onChange={(e) => setAddress({ ...address, city: e.target.value })} />
                      </label>
                      <label>
                        {t('checkout.postal_code')} <span>{t('checkout.optional')}</span>
                        <input maxLength={20} value={address.postal_code} onChange={(e) => setAddress({ ...address, postal_code: e.target.value })} />
                      </label>
                      <button className="primary" disabled={saving}>
                        {saving ? t('checkout.saving') : t('checkout.save_address')}
                      </button>
                    </form>
                  )}
                  {addressError && (
                    <p className="checkout-error" role="alert">
                      {addressError}
                    </p>
                  )}
                </div>
              )}
            </section>

            <section className="checkout-panel">
              <div className="checkout-panel-head">
                <h2>
                  <Package size={18} /> {t('checkout.items_by_seller')}
                </h2>
                <button className="checkout-link" onClick={editCart}>
                  {t('checkout.edit_cart')}
                </button>
              </div>
              {loading && <p>{t('detail.loading')}</p>}
              {error && (
                <p className="checkout-error" role="alert">
                  {error}
                </p>
              )}
              {preview?.sellers.map((seller) => (
                <div className="checkout-seller" key={seller.seller_id}>
                  <div className="checkout-seller-head">
                    <strong>{seller.seller_name}</strong>
                    <span>{seller.shipping_centimes !== null ? money(seller.shipping_centimes) : t('checkout.to_confirm')}</span>
                  </div>
                  {seller.items.map((line) => (
                    <div className="checkout-line" key={line.variant_id}>
                      <img src={imageSource(line.image)} alt="" />
                      <div>
                        <strong>{line.name}</strong>
                        <small>
                          {t('checkout.qty')} : {line.quantity}
                        </small>
                      </div>
                      <strong>{money(line.total_centimes)}</strong>
                    </div>
                  ))}
                </div>
              ))}
            </section>

            <section className="checkout-panel">
              <div className="checkout-panel-head">
                <h2>
                  <CreditCard size={18} /> {t('checkout.payment_title')}
                </h2>
                {preview?.checkout_available && <span className="eyebrow">{t('checkout.sandbox_badge')}</span>}
              </div>

              {!preview?.checkout_available ? (
                <p>{t('checkout.payment_unavailable')}</p>
              ) : (
                <div className="checkout-info payment-methods">
                  <label className={`payment-option ${paymentMethod === 'sandbox_card' ? 'selected' : ''}`}>
                    <input
                      type="radio"
                      name="payment_method"
                      checked={paymentMethod === 'sandbox_card'}
                      onChange={() => setPaymentMethod('sandbox_card')}
                    />
                    <div>
                      <strong>{t('checkout.method_card')}</strong>
                      <small>{t('checkout.method_card_desc')}</small>
                    </div>
                  </label>
                  <label className={`payment-option ${paymentMethod === 'cod' ? 'selected' : ''}`}>
                    <input
                      type="radio"
                      name="payment_method"
                      checked={paymentMethod === 'cod'}
                      onChange={() => setPaymentMethod('cod')}
                    />
                    <div>
                      <strong>{t('checkout.method_cod')}</strong>
                      <small>{t('checkout.method_cod_desc')}</small>
                    </div>
                  </label>

                  {pendingOrder && (
                    <div className="sandbox-3ds-box">
                      <span className="eyebrow">
                        <ShieldCheck size={14} /> {t('checkout.3ds_title')}
                      </span>
                      <p>
                        <strong>#{pendingOrder.id}</strong> · {pendingOrder.payment?.reference} · {money(pendingOrder.total_centimes)}
                      </p>
                      <p>{t('checkout.3ds_desc')}</p>
                      <div className="action-row">
                        <button className="primary" disabled={confirming3ds} onClick={() => void resolve3ds('authorized')}>
                          <Check size={15} /> {t('checkout.3ds_authorize')}
                        </button>
                        <button type="button" className="checkout-link" disabled={confirming3ds} onClick={() => void resolve3ds('failed')}>
                          {t('checkout.3ds_fail')}
                        </button>
                      </div>
                    </div>
                  )}
                </div>
              )}
            </section>
          </div>

          <aside className="checkout-summary">
            <h2>{t('checkout.summary_title')}</h2>
            <div>
              <span>
                {t('checkout.items_count')} ({cart.length})
              </span>
              <strong>{preview ? money(preview.subtotal_centimes) : '—'}</strong>
            </div>
            <div>
              <span>{t('checkout.shipping')}</span>
              <strong>{preview && preview.shipping_centimes !== null ? money(preview.shipping_centimes) : t('checkout.to_confirm')}</strong>
            </div>
            <div className="checkout-grand-total">
              <span>{t('checkout.total')}</span>
              <strong>{preview && preview.total_centimes !== null ? money(preview.total_centimes) : t('checkout.to_confirm')}</strong>
            </div>
            <p>{preview?.checkout_available ? t('checkout.method_card_desc') : t('checkout.payment_unavailable')}</p>
            <button
              className="primary"
              disabled={!preview?.checkout_available || placing || !!pendingOrder || !preview?.sellers.length}
              onClick={() => void placeOrder()}
            >
              {placing ? t('checkout.processing') : t('checkout.place_order')} <ArrowRight size={16} />
            </button>
          </aside>
        </div>
      )}
    </main>
  );
}
