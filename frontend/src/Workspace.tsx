import React, { useEffect, useState } from 'react';
import { ArrowRight, Download, FileText, Lock, RefreshCw, ShieldCheck, Trash2, Users } from 'lucide-react';
import { imageSource, post, request, token } from './api';
import { DisputeThread, downloadPrivate } from './DisputeThread';
import { ReviewForm, ReviewModeration, Reviews } from './Reviews';
import { ProductImageUpload } from './ProductImageUpload';
import { useI18n } from './i18n';

type ReturnItem = { id: number; quantity: number; status: string; tracking_code?: string | null };
type Line = {
  id: number;
  variant_id: number;
  product_name: string;
  image: string | null;
  quantity: number;
  refunded_quantity?: number;
  unit_price_centimes: number;
  returns: ReturnItem[];
};
type Sub = {
  id: number;
  seller_name: string | null;
  status: string;
  shipping_centimes: number;
  carrier_name?: string | null;
  carrier_tracking_code?: string | null;
  payment_method?: string | null;
  lines: Line[];
  disputes?: { id: number; status: string; reason: string }[];
};
type Order = {
  id: number;
  created_at: string;
  total_centimes: number;
  status: string;
  payment_method?: string | null;
  payment_status?: string | null;
  payment_reference?: string | null;
  shipping_address?: { full_name?: string; city?: string; address_line?: string } | null;
  sub_orders: Sub[];
};
type SellerProduct = {
  product_id: number;
  id: number;
  name: string;
  image: string | null;
  sku: string;
  price_centimes: number;
  stock_physical: number;
  stock_reserved: number;
};
type Category = { id: number; name: string };
type KycDoc = { id: number; document_type: string; original_name: string };
type SellerEvent = { id: number; action: string; to_status: string; comment: string | null; actor_name: string | null; created_at: string };
type SellerDossier = {
  id: number;
  shop_name: string;
  status: string;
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
  terms_accepted: boolean;
  terms_version: string | null;
  terms_signed_name: string | null;
  terms_signature_hash: string | null;
  documents: KycDoc[];
  history: SellerEvent[];
};
type Dashboard = {
  sellers: SellerDossier[];
  disputes: { id: number; sub_order_id: number; status: string; reason: string }[];
  ledger_debits: number | null;
  ledger_credits: number | null;
  escrow_summary?: { pending_release_count: number; releasable_now_count: number; released_count: number } | null;
  sandbox_enabled?: boolean;
};
type ShopCollaborator = {
  id: number;
  user_email: string;
  permission: 'catalog' | 'orders';
  user_id: number | null;
  user_name: string | null;
  created_at: string;
};

function ProductEditor({ product, onSaved }: { product: SellerProduct; onSaved: () => void }) {
  const [price, setPrice] = useState((product.price_centimes / 100).toFixed(2));
  const [stock, setStock] = useState(String(product.stock_physical));
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    const match = /^(\d+)(?:[.,](\d{1,2}))?$/.exec(price);
    if (!match) {
      setError('Enter a valid price.');
      return;
    }
    try {
      setBusy(true);
      setError('');
      const cents = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
      await request(`/seller/variants/${product.id}`, {
        method: 'PATCH',
        body: JSON.stringify({ price_centimes: cents, stock_physical: Number(stock) }),
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not update product.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="product-edit" onSubmit={save}>
      <div>
        <strong>{product.name}</strong>
        <small>
          {product.sku} · {product.stock_reserved} reserved
        </small>
      </div>
      <label>
        Price (MAD)
        <input value={price} onChange={(e) => setPrice(e.target.value)} inputMode="decimal" required />
      </label>
      <label>
        Stock
        <input type="number" value={stock} onChange={(e) => setStock(e.target.value)} min={product.stock_reserved} required />
      </label>
      <button disabled={busy}>Save</button>
      {error && <small role="alert">{error}</small>}
    </form>
  );
}

function AddVariant({ productId, onSaved }: { productId: number; onSaved: () => void }) {
  const [open, setOpen] = useState(false);
  const [sku, setSku] = useState('');
  const [price, setPrice] = useState('');
  const [stock, setStock] = useState('');
  const [attribute, setAttribute] = useState('');
  const [error, setError] = useState('');

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    const match = /^(\d+)(?:[.,](\d{1,2}))?$/.exec(price);
    if (!match) {
      setError('Enter a valid price.');
      return;
    }
    try {
      setError('');
      await post(`/seller/products/${productId}/variants`, {
        sku,
        price_centimes: Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0')),
        stock_physical: Number(stock),
        attributes: attribute ? { option: attribute } : {},
      });
      setOpen(false);
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not add variant.');
    }
  };

  return (
    <div>
      {!open ? (
        <button className="link-action" onClick={() => setOpen(true)}>
          Add variant ↗
        </button>
      ) : (
        <form className="variant-form" onSubmit={submit}>
          <input placeholder="Variant SKU" value={sku} onChange={(e) => setSku(e.target.value)} required />
          <input placeholder="Option (e.g. blue)" value={attribute} onChange={(e) => setAttribute(e.target.value)} />
          <input placeholder="Price in MAD" value={price} onChange={(e) => setPrice(e.target.value)} required />
          <input type="number" min="0" placeholder="Stock" value={stock} onChange={(e) => setStock(e.target.value)} required />
          <button className="link-action">Save variant</button>
          <button type="button" onClick={() => setOpen(false)}>
            Cancel
          </button>
          {error && <small role="alert">{error}</small>}
        </form>
      )}
    </div>
  );
}

export function Workspace({
  area,
  go,
  canModerate,
  userRole = '',
  sellerPermission = null,
}: {
  area: 'seller' | 'admin' | 'orders';
  go: (url: string) => void;
  canModerate: boolean;
  userRole?: string;
  sellerPermission?: 'owner' | 'catalog' | 'orders' | null;
}) {
  const { t, money, statusLabel, formatDate } = useI18n();
  const [senderAddress, setSenderAddress] = useState('');
  const [products, setProducts] = useState<SellerProduct[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [collaborators, setCollaborators] = useState<ShopCollaborator[]>([]);
  const [collabEmail, setCollabEmail] = useState('');
  const [collabPerm, setCollabPerm] = useState<'catalog' | 'orders'>('catalog');
  const [productName, setProductName] = useState('');
  const [sku, setSku] = useState('');
  const [price, setPrice] = useState('');
  const [stock, setStock] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [message, setMessage] = useState('');
  const [orders, setOrders] = useState<Order[]>([]);
  const [subs, setSubs] = useState<Sub[]>([]);
  const [dashboard, setDashboard] = useState<Dashboard | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [payoutBusy, setPayoutBusy] = useState<'standard' | 'sandbox' | null>(null);
  const [payoutFeedback, setPayoutFeedback] = useState<{ kind: 'success' | 'info' | 'error'; text: string; detail?: string } | null>(null);
  const [reason, setReason] = useState('');
  const [returnQty, setReturnQty] = useState<Record<number, number>>({});
  const [sellerFilter, setSellerFilter] = useState<string>('all');
  const [decisionNotes, setDecisionNotes] = useState<Record<number, string>>({});

  const isFinance = userRole === 'admin' || userRole === 'finance';
  const isModerator = userRole === 'admin' || userRole === 'moderator' || canModerate;
  const adminTabs: ('all' | 'finance' | 'sellers' | 'disputes')[] =
    userRole === 'admin'
      ? ['all', 'finance', 'sellers', 'disputes']
      : userRole === 'finance'
      ? ['finance']
      : ['sellers', 'disputes'];
  const [adminTab, setAdminTab] = useState<'all' | 'finance' | 'sellers' | 'disputes'>(adminTabs[0]);

  useEffect(() => {
    if (!adminTabs.includes(adminTab)) {
      setAdminTab(adminTabs[0]);
    }
  }, [userRole]);

  const effectivePerm = sellerPermission ?? (userRole === 'seller' ? 'owner' : null);
  const canCatalog = effectivePerm === 'owner' || effectivePerm === 'catalog';
  const canOrders = effectivePerm === 'owner' || effectivePerm === 'orders';
  const isShopOwner = effectivePerm === 'owner';

  const load = async () => {
    if (!token()) {
      setError('Please sign in to view this area.');
      return;
    }
    try {
      setError('');
      if (area === 'orders') setOrders(await request<Order[]>('/orders'));
      if (area === 'seller') {
        const [orderRows, productRows, categoryRows, collabRows] = await Promise.all([
          canOrders ? request<Sub[]>('/seller/orders') : Promise.resolve([]),
          canCatalog ? request<SellerProduct[]>('/seller/products') : Promise.resolve([]),
          canCatalog ? request<Category[]>('/categories') : Promise.resolve([]),
          isShopOwner ? request<ShopCollaborator[]>('/seller/collaborators') : Promise.resolve([]),
        ]);
        setSubs(orderRows);
        setProducts(productRows);
        setCategories(categoryRows);
        setCollaborators(collabRows);
      }
      if (area === 'admin') setDashboard(await request<Dashboard>('/admin/dashboard'));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not load this area.');
    }
  };

  useEffect(() => {
    void load();
    const timer = setInterval(() => void load(), 5000);
    return () => clearInterval(timer);
  }, [area, effectivePerm, userRole]);

  const createProduct = async (e: React.FormEvent) => {
    e.preventDefault();
    const match = /^(\d+)(?:[.,](\d{1,2}))?$/.exec(price);
    if (!match) {
      setError('Enter a valid price with up to two decimal places.');
      return;
    }
    const cents = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
    try {
      setBusy(true);
      setError('');
      await post('/seller/products', {
        name: productName,
        sku,
        category_id: Number(categoryId),
        price_centimes: cents,
        stock_physical: Number(stock),
      });
      setProductName('');
      setSku('');
      setPrice('');
      setStock('');
      setMessage('Product created. Search indexing may take a moment.');
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Unable to create product.');
    } finally {
      setBusy(false);
    }
  };

  const act = async (path: string, body: unknown) => {
    try {
      setBusy(true);
      setError('');
      await post(path, body);
      setMessage('Update submitted.');
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'The action failed.');
    } finally {
      setBusy(false);
    }
  };

  const triggerPayout = async (mode: 'standard' | 'sandbox') => {
    const endpoint = mode === 'sandbox' ? '/admin/sandbox/release-escrow' : '/admin/escrow/release';
    try {
      setPayoutBusy(mode);
      setPayoutFeedback(null);
      setError('');
      const res = await post<{
        released_count: number;
        pending_delivered_count?: number;
        waiting_7d_count?: number;
        blocked_count?: number;
      }>(endpoint, {});
      const released = res.released_count ?? 0;
      if (released > 0) {
        setPayoutFeedback({
          kind: 'success',
          text: `${released} ${released === 1 ? t('ws.payout_released_one') : t('ws.payout_released_many')}`,
        });
      } else {
        const details: string[] = [];
        if ((res.waiting_7d_count ?? 0) > 0) {
          details.push(`${res.waiting_7d_count} ${t('ws.payout_waiting_7d')}`);
        }
        if ((res.blocked_count ?? 0) > 0) {
          details.push(`${res.blocked_count} ${t('ws.payout_blocked')}`);
        }
        if (details.length === 0) {
          details.push(t('ws.payout_how_to_test'));
        }
        setPayoutFeedback({
          kind: 'info',
          text: t('ws.payout_none'),
          detail: details.join(' '),
        });
      }
      await load();
    } catch (e) {
      setPayoutFeedback({
        kind: 'error',
        text: e instanceof Error ? e.message : t('ws.payout_error'),
      });
    } finally {
      setPayoutBusy(null);
    }
  };

  if (!token()) {
    return (
      <main className="simple-page">
        <span className="eyebrow">SOUQHUB</span>
        <h1>
          {t('auth.welcome_1')} <em>{t('auth.welcome_2')}</em>
        </h1>
        <p>{t('auth.lead')}</p>
        <button className="primary" onClick={() => go('/login')}>
          {t('checkout.signin_google')} <ArrowRight size={17} />
        </button>
      </main>
    );
  }

  const businessTypeLabel = (code: string | null) =>
    (
      {
        auto_entrepreneur: 'Auto-entrepreneur',
        sarl: 'SARL',
        sa: 'SA',
        cooperative: 'Coopérative',
        individual: 'Vendeur individuel',
      } as Record<string, string>
    )[code || ''] ||
    code ||
    t('ws.not_provided');

  const docTypeLabel = (code: string) =>
    (
      {
        identity_card: t('ws.doc_identity_card'),
        rib_certificate: t('ws.doc_rib_certificate'),
        business_registration: t('ws.doc_business_registration'),
        other: t('ws.doc_other'),
      } as Record<string, string>
    )[code] || code;

  const formatHistoryComment = (comment: string | null, sigHash: string | null) => {
    if (!comment) return null;
    const match = /^(?:Dossier KYC (?:initialisé|complet signé électroniquement)|Dossier envoyé et signé électroniquement)(?:\s*\((?:signature\s*)?([a-f0-9]{16,64})\))?$/i.exec(
      comment.trim()
    );
    if (match) {
      return { text: t('ws.dossier_event_signed'), signature: match[1] || sigHash || undefined };
    }
    return { text: comment, signature: undefined };
  };

  const filteredSellers =
    dashboard?.sellers.filter((s) => sellerFilter === 'all' || s.status === sellerFilter) ?? [];

  return (
    <main className="workspace section">
      <div className="workspace-heading">
        <div>
          <span className="eyebrow">SOUQHUB — {area.toUpperCase()}</span>
          <h1>
            {area === 'seller' ? t('ws.seller_title_1') : area === 'admin' ? t('ws.admin_title_1') : t('ws.orders_title_1')}
            <br />
            <em>{area === 'seller' ? t('ws.seller_title_2') : area === 'admin' ? t('ws.admin_title_2') : t('ws.orders_title_2')}</em>
          </h1>
        </div>
        <div className="workspace-heading-actions">
          {area === 'admin' && userRole === 'admin' && <button className="workspace-storefront" type="button" onClick={() => go('/')}>{t('nav.view_storefront')} <ArrowRight size={16} /></button>}
          <button className="underlined" onClick={() => void load()}>
            <RefreshCw size={16} /> {t('ws.refresh')}
          </button>
        </div>
      </div>
      {error && (
        <div className="notice" role="alert">
          {error}
        </div>
      )}
      {message && (
        <div className="notice" role="status">
          {message}
        </div>
      )}

      {area === 'orders' && (
        <>
          <p className="workspace-intro">{t('ws.orders_intro')}</p>
          {orders.length === 0 && !error && <p className="empty">{t('ws.no_orders')}</p>}
          {orders.map((order) => (
            <article className="order-card order-overview" key={order.id}>
              <div className="order-head">
                <div>
                  <span className="eyebrow">
                    {t('ws.order_no')} {order.id}
                  </span>
                  <small>
                    {t('ws.placed_on')} {formatDate(order.created_at)}
                    {order.payment_method ? ` · ${order.payment_method.toUpperCase()}` : ''}
                    {order.shipping_address?.city ? ` · ${order.shipping_address.city}` : ''}
                  </small>
                </div>
                <div className="order-head-total">
                  <span className="status">{statusLabel(order.status)}</span>
                  <strong>{money(order.total_centimes)}</strong>
                </div>
              </div>

              {order.payment_status === 'requires_3ds' && order.sub_orders.some((s) => s.status === 'pending_payment') && (
                <div className="action-row" style={{ padding: '14px 26px', background: '#f5ece7' }}>
                  <button className="primary" disabled={busy} onClick={() => void act(`/payments/sandbox/${order.id}/confirm`, { outcome: 'authorized' })}>
                    {t('ws.pay_3ds_now')}
                  </button>
                </div>
              )}

              {order.sub_orders.map((sub) => (
                <section className="suborder" key={sub.id}>
                  <div className="row">
                    <div>
                      <span className="eyebrow">
                        {t('ws.sub_no')} {sub.id}
                      </span>
                      <h3>{sub.seller_name || 'Vendeur SouqHub'}</h3>
                      {sub.carrier_tracking_code && (
                        <small>
                          {t('ws.tracking')} : {sub.carrier_tracking_code}
                        </small>
                      )}
                    </div>
                    <span className="status">{statusLabel(sub.status)}</span>
                  </div>
                  {sub.lines.map((line) => {
                    const maxReturn = Math.max(0, line.quantity - (line.refunded_quantity ?? 0));
                    const chosenQty = Math.min(maxReturn, Math.max(1, returnQty[line.id] ?? 1));
                    return (
                      <div className="order-product" key={line.id}>
                        <img src={imageSource(line.image)} alt="" />
                        <div className="order-product-info">
                          <strong>{line.product_name}</strong>
                          <small>
                            {t('checkout.qty')} : {line.quantity}
                            {(line.refunded_quantity ?? 0) > 0 ? ` · ${t('status.refunded') || statusLabel('refunded')} : ${line.refunded_quantity}` : ''}
                          </small>
                          <strong>{money(line.unit_price_centimes * line.quantity)}</strong>
                          {['delivered', 'completed'].includes(sub.status) && <ReviewForm lineId={line.id} />}
                          {sub.status === 'delivered' && maxReturn > 0 && (
                            <div className="action-row">
                              {maxReturn > 1 && (
                                <label>
                                  {t('ws.return_qty')}{' '}
                                  <input
                                    type="number"
                                    min={1}
                                    max={maxReturn}
                                    value={chosenQty}
                                    onChange={(e) => setReturnQty({ ...returnQty, [line.id]: Number(e.target.value) })}
                                    style={{ width: 64, padding: 6 }}
                                  />
                                </label>
                              )}
                              <button
                                className="link-action"
                                disabled={busy}
                                onClick={() => {
                                  if (!senderAddress.trim()) {
                                    setError(t('ws.return_address_buyer'));
                                    return;
                                  }
                                  void act(`/lines/${line.id}/returns`, {
                                    quantity: chosenQty,
                                    reason: reason || t('ws.request_return'),
                                    sender_address: senderAddress,
                                  });
                                }}
                              >
                                {t('ws.request_return')} ↗
                              </button>
                            </div>
                          )}
                          {line.returns?.map((r) => (
                            <div key={r.id}>
                              <small>
                                #{r.id} · {statusLabel(r.status)} {r.tracking_code ? `(${r.tracking_code})` : ''}
                              </small>
                              {['accepted', 'refunded'].includes(r.status) && (
                                <button
                                  type="button"
                                  className="link-action"
                                  onClick={() =>
                                    void downloadPrivate(`/returns/${r.id}/label`, `souqhub-return-${r.id}.html`).catch((e) =>
                                      setError(e instanceof Error ? e.message : 'Label unavailable')
                                    )
                                  }
                                >
                                  ↓ {t('ws.download_label')}
                                </button>
                              )}
                            </div>
                          ))}
                        </div>
                      </div>
                    );
                  })}
                  <div className="order-shipping">
                    <span>{t('ws.shipping_fee')}</span>
                    <strong>{money(sub.shipping_centimes)}</strong>
                  </div>
                  {sub.disputes?.map((d) => (
                    <div key={d.id}>
                      <small>
                        #{d.id} · {statusLabel(d.status)}
                      </small>
                      <DisputeThread id={d.id} closed={d.status !== 'open'} />
                    </div>
                  ))}
                  <div className="action-row">
                    {['pending_payment', 'confirmed', 'accepted', 'preparing'].includes(sub.status) && (
                      <button disabled={busy} onClick={() => void act(`/sub-orders/${sub.id}/cancel`, {})}>
                        {t('ws.cancel_sub')} ↗
                      </button>
                    )}
                    {['confirmed', 'accepted', 'preparing', 'shipped', 'delivered'].includes(sub.status) && (
                      <button disabled={busy} onClick={() => void act(`/sub-orders/${sub.id}/disputes`, { reason: reason || 'Problème de commande' })}>
                        {t('ws.open_dispute')} ↗
                      </button>
                    )}
                  </div>
                </section>
              ))}
            </article>
          ))}
          {orders.length > 0 && (
            <div className="order-support">
              <label className="reason">
                {t('ws.return_address_buyer')}
                <textarea value={senderAddress} onChange={(e) => setSenderAddress(e.target.value)} />
              </label>
              <label className="reason">
                {t('ws.reason_label')}
                <input value={reason} onChange={(e) => setReason(e.target.value)} />
              </label>
            </div>
          )}
        </>
      )}

      {area === 'seller' && (
        <>
          {canCatalog && (
            <>
              <h2>
                Your <em>catalogue.</em>
              </h2>
              <div className="seller-products">
                {products.map((p, index) => (
                  <React.Fragment key={p.id}>
                    <ProductEditor product={p} onSaved={() => void load()} />
                    {products.findIndex((other) => other.product_id === p.product_id) === index && (
                      <ProductImageUpload productId={p.product_id} name={p.name} image={p.image} onSaved={() => void load()} />
                    )}
                    <AddVariant productId={p.product_id} onSaved={() => void load()} />
                  </React.Fragment>
                ))}
              </div>
              <form className="product-form" onSubmit={createProduct}>
                <h3>Add a product</h3>
                <input placeholder="Product name" value={productName} onChange={(e) => setProductName(e.target.value)} required />
                <input placeholder="SKU" value={sku} onChange={(e) => setSku(e.target.value)} required />
                <select value={categoryId} onChange={(e) => setCategoryId(e.target.value)} required>
                  <option value="">Choose category</option>
                  {categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
                <input placeholder="Price in MAD" value={price} onChange={(e) => setPrice(e.target.value)} required inputMode="decimal" />
                <input type="number" min="0" placeholder="Stock quantity" value={stock} onChange={(e) => setStock(e.target.value)} required />
                <button className="primary" disabled={busy}>
                  Add product <ArrowRight size={16} />
                </button>
              </form>
              <h2>
                Les avis <em>clients.</em>
              </h2>
              <Reviews seller />
            </>
          )}

          {isShopOwner && (
            <section className="team-box">
              <h2>
                {t('ws.team_title_1')} <em>{t('ws.team_title_2')}</em>
              </h2>
              <form
                className="product-form team-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  void post('/seller/collaborators', { email: collabEmail, permission: collabPerm })
                    .then(() => {
                      setCollabEmail('');
                      setMessage('Collaborateur ajouté.');
                      return load();
                    })
                    .catch((err) => setError(err instanceof Error ? err.message : 'Unable to add collaborator.'));
                }}
              >
                <input
                  type="email"
                  required
                  placeholder={t('ws.team_email')}
                  value={collabEmail}
                  onChange={(e) => setCollabEmail(e.target.value)}
                />
                <select value={collabPerm} onChange={(e) => setCollabPerm(e.target.value as 'catalog' | 'orders')}>
                  <option value="catalog">{t('ws.team_perm_catalog')}</option>
                  <option value="orders">{t('ws.team_perm_orders')}</option>
                </select>
                <button className="primary" disabled={busy}>
                  <Users size={15} /> {t('ws.team_add')}
                </button>
              </form>
              {collaborators.length === 0 ? (
                <p className="empty">{t('ws.team_empty')}</p>
              ) : (
                collaborators.map((c) => (
                  <div className="admin-row" key={c.id}>
                    <div>
                      <strong>{c.user_name || c.user_email}</strong>
                      <small>
                        {c.user_email} · {c.permission === 'catalog' ? t('ws.team_perm_catalog') : t('ws.team_perm_orders')}
                      </small>
                    </div>
                    <button
                      type="button"
                      className="secondary-btn"
                      disabled={busy}
                      onClick={() => {
                        setBusy(true);
                        void request(`/seller/collaborators/${c.id}`, { method: 'DELETE' })
                          .then(() => load())
                          .catch((err) => setError(err instanceof Error ? err.message : 'Unable to remove collaborator.'))
                          .finally(() => setBusy(false));
                      }}
                    >
                      <Trash2 size={14} /> {t('ws.team_remove')}
                    </button>
                  </div>
                ))
              )}
            </section>
          )}

          {canOrders && (
            <>
              <h2>
                Seller <em>orders.</em>
              </h2>
              {subs.length === 0 && !error && <p className="empty">No seller orders yet.</p>}
              {subs.map((sub) => (
                <article className="order-card" key={sub.id}>
                  <div className="order-head">
                    <div>
                      <span className="eyebrow">SELLER ORDER #{sub.id}</span>
                      <h3>
                        {sub.payment_method ? sub.payment_method.toUpperCase() : 'CARD'} {sub.carrier_tracking_code ? `· ${sub.carrier_tracking_code}` : ''}
                      </h3>
                    </div>
                    <span className="status">{statusLabel(sub.status)}</span>
                  </div>
                  {sub.lines.map((line) => (
                    <div className="line" key={line.id}>
                      <span>
                        {line.product_name} × {line.quantity}
                      </span>
                      <span>{money(line.unit_price_centimes)}</span>
                      {line.returns?.map((r) => (
                        <div key={r.id}>
                          Return #{r.id} · {statusLabel(r.status)}{' '}
                          {r.status === 'requested' && (
                            <button disabled={busy} onClick={() => void act(`/returns/${r.id}/accept`, {})}>
                              {t('ws.accept_return')}
                            </button>
                          )}{' '}
                          {r.status === 'accepted' && (
                            <button disabled={busy} onClick={() => void act(`/returns/${r.id}/receive`, {})}>
                              {t('ws.receive_refund')}
                            </button>
                          )}
                        </div>
                      ))}
                    </div>
                  ))}
                  {sub.disputes?.map((d) => (
                    <DisputeThread key={d.id} id={d.id} closed={d.status !== 'open'} />
                  ))}
                  <div className="action-row">
                    {sub.status === 'confirmed' && (
                      <button disabled={busy} onClick={() => void act(`/seller/orders/${sub.id}/advance`, { status: 'accepted' })}>
                        {t('ws.accept_order')} ↗
                      </button>
                    )}
                    {sub.status === 'accepted' && (
                      <button disabled={busy} onClick={() => void act(`/seller/orders/${sub.id}/advance`, { status: 'preparing' })}>
                        {t('ws.prepare_order')} ↗
                      </button>
                    )}
                    {sub.status === 'preparing' && (
                      <button disabled={busy} onClick={() => void act(`/sandbox/carrier/${sub.id}`, { status: 'shipped' })}>
                        {t('ws.sandbox_ship')} ↗
                      </button>
                    )}
                    {sub.status === 'shipped' && (
                      <button disabled={busy} onClick={() => void act(`/sandbox/carrier/${sub.id}`, { status: 'delivered' })}>
                        {t('ws.sandbox_deliver')} ↗
                      </button>
                    )}
                  </div>
                </article>
              ))}
            </>
          )}
        </>
      )}

      {area === 'admin' && dashboard && (
        <>
          <div className="filters admin-tabs" role="tablist" aria-label="Back office">
            {adminTabs.map((tab) => (
              <button key={tab} className={adminTab === tab ? 'active' : ''} onClick={() => setAdminTab(tab)}>
                {t(`ws.tab_${tab}`)}
              </button>
            ))}
          </div>

          {isFinance && (adminTab === 'all' || adminTab === 'finance') && (
            <>
              <div className="metrics">
                <div>
                  <span className="eyebrow">{t('ws.metric_debits')}</span>
                  <h3>{money(dashboard.ledger_debits ?? 0)}</h3>
                </div>
                <div>
                  <span className="eyebrow">{t('ws.metric_credits')}</span>
                  <h3>{money(dashboard.ledger_credits ?? 0)}</h3>
                </div>
                <div>
                  <span className="eyebrow">{t('ws.tab_finance')}</span>
                  <h3>
                    {dashboard.escrow_summary ? `${dashboard.escrow_summary.pending_release_count} / ${dashboard.escrow_summary.released_count}` : '0 / 0'}
                  </h3>
                </div>
              </div>

              <div className="admin-payout-wrap">
                <div className="action-row admin-payout-actions">
                  <button
                    type="button"
                    className="primary"
                    disabled={busy || payoutBusy !== null}
                    onClick={() => void triggerPayout('standard')}
                  >
                    {payoutBusy === 'standard' ? t('ws.payout_processing') : t('ws.admin_release_escrow')}
                  </button>
                  {dashboard.sandbox_enabled && (
                    <button
                      type="button"
                      className="secondary-btn"
                      disabled={busy || payoutBusy !== null}
                      onClick={() => void triggerPayout('sandbox')}
                    >
                      {payoutBusy === 'sandbox' ? t('ws.payout_processing') : t('ws.admin_sandbox_release')}
                    </button>
                  )}
                  <button
                    type="button"
                    className="secondary-btn"
                    onClick={() =>
                      void downloadPrivate('/admin/ledger/export', `souqhub-grand-livre-${new Date().toISOString().slice(0, 10)}.csv`).catch((e) =>
                        setError(e instanceof Error ? e.message : 'Export impossible.')
                      )
                    }
                  >
                    <Download size={14} /> {t('ws.export_ledger_csv')}
                  </button>
                </div>
                {payoutFeedback && (
                  <div
                    className={`payout-feedback payout-feedback-${payoutFeedback.kind}`}
                    role={payoutFeedback.kind === 'error' ? 'alert' : 'status'}
                  >
                    <strong>{payoutFeedback.text}</strong>
                    {payoutFeedback.detail && <p>{payoutFeedback.detail}</p>}
                  </div>
                )}
              </div>
            </>
          )}

          {isModerator && (adminTab === 'all' || adminTab === 'sellers') && (
            <>
              <h2>{t('ws.admin_sellers')}</h2>
              <div className="filters" style={{ marginTop: 12 }}>
                {(['all', 'pending', 'changes_requested', 'approved', 'rejected'] as const).map((status) => (
                  <button key={status} className={sellerFilter === status ? 'active' : ''} onClick={() => setSellerFilter(status)}>
                    {status === 'all' ? t('nav.all') : statusLabel(status)}
                  </button>
                ))}
              </div>

              {filteredSellers.map((s) => (
                <article className="order-card dossier-card" key={s.id}>
                  <div className="order-head">
                    <div>
                      <span className="eyebrow">
                        {t('ws.dossier_no')} {s.id}
                      </span>
                      <h3>{s.shop_name}</h3>
                    </div>
                    <span className="status">{statusLabel(s.status)}</span>
                  </div>

                  <div className="dossier-grid">
                    <div>
                      <small>{t('ws.label_identity')}</small>
                      <p>
                        {s.identity_full_name || t('ws.not_provided')} · CIN {s.identity_cin_masked || t('ws.not_provided')} · {s.identity_phone || t('ws.not_provided')}
                      </p>
                    </div>
                    <div>
                      <small>{t('ws.label_company')}</small>
                      <p>
                        {businessTypeLabel(s.business_type)} · {s.company_name || t('ws.not_provided')} · ICE {s.ice_number || t('ws.not_provided')} · RC {s.rc_number || t('ws.not_provided')} · {s.city || t('ws.not_provided')}
                      </p>
                    </div>
                    <div>
                      <small>{t('ws.label_bank')}</small>
                      <p>
                        <Lock size={12} /> {s.bank_name || t('ws.not_provided')} · {s.rib_masked || t('ws.not_provided')}
                      </p>
                    </div>
                    <div>
                      <small>{t('ws.label_contract')}</small>
                      <p title={s.terms_signature_hash ? `Signature : ${s.terms_signature_hash}` : undefined}>
                        <ShieldCheck size={12} /> {s.terms_accepted ? `${t('ws.dossier_signed_by')} ${s.terms_signed_name}` : t('ws.unsigned')}
                      </p>
                    </div>
                  </div>

                  {s.documents?.length > 0 && (
                    <div className="action-row">
                      {s.documents.map((doc) => (
                        <button
                          key={doc.id}
                          type="button"
                          className="link-action"
                          onClick={() => void downloadPrivate(`/seller/kyc-documents/${doc.id}`, doc.original_name)}
                        >
                          <FileText size={13} /> {docTypeLabel(doc.document_type)} : {doc.original_name}
                        </button>
                      ))}
                    </div>
                  )}

                  {s.history?.length > 0 && (
                    <div className="onboarding-history">
                      <ul>
                        {s.history.map((ev) => {
                          const formatted = formatHistoryComment(ev.comment, s.terms_signature_hash);
                          return (
                            <li key={ev.id}>
                              <strong>{statusLabel(ev.to_status)}</strong> · <small>{ev.actor_name || 'Système'}</small> ·{' '}
                              <small>{formatDate(ev.created_at)}</small>
                              {formatted && (
                                <p title={formatted.signature ? `Signature : ${formatted.signature}` : undefined}>
                                  {formatted.text}
                                </p>
                              )}
                            </li>
                          );
                        })}
                      </ul>
                    </div>
                  )}

                  {['pending', 'changes_requested'].includes(s.status) && (
                    <div className="dossier-decision">
                      <input
                        value={decisionNotes[s.id] ?? ''}
                        onChange={(e) => setDecisionNotes({ ...decisionNotes, [s.id]: e.target.value })}
                        placeholder={t('ws.admin_reason_placeholder')}
                      />
                      <div className="action-row">
                        <button
                          className="primary"
                          disabled={busy}
                          onClick={() => void act(`/admin/sellers/${s.id}/decision`, { decision: 'approved', reason: decisionNotes[s.id] || undefined })}
                        >
                          {t('ws.admin_approve')}
                        </button>
                        <button
                          className="secondary-btn"
                          disabled={busy}
                          onClick={() =>
                            void act(`/admin/sellers/${s.id}/decision`, {
                              decision: 'changes_requested',
                              reason: decisionNotes[s.id] || 'Compléments requis',
                            })
                          }
                        >
                          {t('ws.admin_changes')}
                        </button>
                        <button
                          className="secondary-btn"
                          disabled={busy}
                          onClick={() =>
                            void act(`/admin/sellers/${s.id}/decision`, {
                              decision: 'rejected',
                              reason: decisionNotes[s.id] || 'Dossier non conforme',
                            })
                          }
                        >
                          {t('ws.admin_reject')}
                        </button>
                      </div>
                    </div>
                  )}
                </article>
              ))}
            </>
          )}

          {isModerator && (adminTab === 'all' || adminTab === 'disputes') && (
            <>
              <ReviewModeration />
              <h2>{t('ws.admin_disputes')}</h2>
              {dashboard.disputes.length === 0 && <p>{t('ws.no_disputes')}</p>}
              {dashboard.disputes.map((d) => (
                <div className="admin-row" key={d.id}>
                  <div>
                    <strong>
                      {t('ws.dispute_no')} {d.id} · {t('ws.sub_no')} {d.sub_order_id}
                    </strong>
                    <small>
                      {d.reason} · {statusLabel(d.status)}
                    </small>
                    <DisputeThread id={d.id} closed={d.status !== 'open'} />
                  </div>
                  {d.status === 'open' && (
                    <div className="action-row">
                      <button className="secondary-btn" disabled={busy} onClick={() => void act(`/admin/disputes/${d.id}/resolve`, { decision: 'refund_buyer' })}>
                        {t('ws.refund_buyer')}
                      </button>
                      <button className="primary" disabled={busy} onClick={() => void act(`/admin/disputes/${d.id}/resolve`, { decision: 'release_seller' })}>
                        {t('ws.release_seller')}
                      </button>
                    </div>
                  )}
                </div>
              ))}
            </>
          )}
        </>
      )}
    </main>
  );
}
