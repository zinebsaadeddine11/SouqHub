import React, { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { ArrowDown, ArrowLeft, ArrowRight, ArrowUpRight, ChevronDown, Heart, Menu, Pause, Play, Search, ShoppingBag, UserRound, X } from 'lucide-react';
import './style.css';
import './heritage.css';
import './refinement.css';
import { ApiError, imageSource, post, request, token, type User } from './api';
import { Workspace } from './Workspace';
import { GoogleSignIn } from './GoogleSignIn';
import { Reviews } from './Reviews';
import { ProductDetail } from './ProductDetail';
import { SellerApplication } from './SellerApplication';
import { Checkout } from './Checkout';
import { Marquee } from './Marquee';
import { I18nProvider, useI18n } from './i18n';

type Product = { id: number; name: string; maker: string; category: string; price: number; image: string; badge?: string };
type CatalogItem = { id: number; name: string; maker: string; category: string; price_centimes: number; image: string };
type Suggestion = { id: number; name: string; category: string; maker: string; price_centimes: number };

const categories = ['All finds', 'Home & living', 'Accessories', 'Beauty & care'];
const categoryKeys: Record<string, string> = {
  'All finds': 'nav.all',
  'Home & living': 'nav.home',
  Accessories: 'nav.accessories',
  'Beauty & care': 'nav.beauty',
};

function App() {
  const { lang, setLang, t, money } = useI18n();
  const loginDestination = useRef<string | null>(null);
  const [page, setPage] = useState(location.pathname);
  const [products, setProducts] = useState<Product[]>([]);
  const [productPage, setProductPage] = useState(1);
  const [lastProductPage, setLastProductPage] = useState(1);
  const [catalogError, setCatalogError] = useState('');
  const [signedIn, setSignedIn] = useState(false);
  const [user, setUser] = useState<User | null>(null);
  const [sessionLoading, setSessionLoading] = useState(!!token());
  const [sessionError, setSessionError] = useState('');
  const [reviewProduct, setReviewProduct] = useState<Product | null>(null);
  const [profileOpen, setProfileOpen] = useState(false);
  const [announcement, setAnnouncement] = useState('');
  const bagRef = useRef<HTMLButtonElement>(null);
  const profileRef = useRef<HTMLButtonElement>(null);
  const carouselRef = useRef<HTMLDivElement>(null);
  const carouselIndex = useRef(0);
  const [carouselPaused, setCarouselPaused] = useState(false);
  const [category, setCategory] = useState('All finds');
  const [sort, setSort] = useState('relevance');
  const [query, setQuery] = useState('');
  const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
  const [search, setSearch] = useState(false);
  const [menu, setMenu] = useState(false);
  const [cart, setCart] = useState<Product[]>(() => {
    try {
      const saved = JSON.parse(localStorage.getItem('souqhub_cart') || '[]');
      return Array.isArray(saved) ? saved : [];
    } catch {
      return [];
    }
  });
  const [bag, setBag] = useState(false);
  const [liked, setLiked] = useState<number[]>([]);
  const [cursor, setCursor] = useState({ x: -100, y: -100 });

  useEffect(() => {
    let current = true;
    if (!token()) return;
    request<User>('/auth/me')
      .then((account) => {
        if (current) {
          setUser(account);
          setSignedIn(true);
          setSessionError('');
        }
      })
      .catch((error) => {
        if (!current) return;
        if (error instanceof ApiError && error.status === 401) {
          localStorage.removeItem('souqhub_token');
          localStorage.removeItem('souqhub_user');
        } else {
          setSessionError('Impossible de vérifier votre session. Réessayez en actualisant la page.');
        }
        setUser(null);
        setSignedIn(false);
      })
      .finally(() => {
        if (current) setSessionLoading(false);
      });
    return () => {
      current = false;
    };
  }, []);

  useEffect(() => {
    let current = true;
    const timer = setTimeout(() => {
      const params = new URLSearchParams();
      if (query) params.set('q', query);
      if (sort !== 'relevance') params.set('sort', sort);
      params.set('page', String(productPage));
      const slugs: Record<string, string> = {
        'Home & living': 'home-living',
        Accessories: 'accessories',
        'Beauty & care': 'beauty-care',
      };
      if (slugs[category]) params.set('category', slugs[category]);
      request<{ data: CatalogItem[]; last_page: number }>(`/products?${params}`)
        .then((result) => {
          if (current) {
            setCatalogError('');
            setLastProductPage(result.last_page || 1);
            setProducts(
              result.data.map((p) => ({
                id: p.id,
                name: p.name,
                maker: p.maker,
                category: p.category,
                price: p.price_centimes,
                image: imageSource(p.image),
              }))
            );
          }
        })
        .catch((error) => {
          if (current) setCatalogError(error instanceof Error ? error.message : 'Unable to load products.');
        });
    }, 220);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [query, category, sort, productPage]);

  useEffect(() => {
    if (!search || !query.trim()) {
      setSuggestions([]);
      return;
    }
    let active = true;
    const timer = setTimeout(() => {
      request<{ suggestions: Suggestion[] }>(`/products/suggest?q=${encodeURIComponent(query.trim())}`)
        .then((res) => {
          if (active) setSuggestions(res.suggestions || []);
        })
        .catch(() => {
          if (active) setSuggestions([]);
        });
    }, 150);
    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [query, search]);

  useEffect(() => setProductPage(1), [query, category, sort]);

  useEffect(() => {
    if (!profileOpen) return;
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') setProfileOpen(false);
    };
    document.addEventListener('keydown', closeOnEscape);
    return () => {
      document.removeEventListener('keydown', closeOnEscape);
      profileRef.current?.focus();
    };
  }, [profileOpen]);

  useEffect(() => {
    localStorage.setItem('souqhub_cart', JSON.stringify(cart));
  }, [cart]);

  useEffect(() => {
    const pop = () => setPage(location.pathname);
    addEventListener('popstate', pop);
    const move = (e: MouseEvent) => setCursor({ x: e.clientX, y: e.clientY });
    addEventListener('mousemove', move);
    return () => {
      removeEventListener('popstate', pop);
      removeEventListener('mousemove', move);
    };
  }, []);

  const go = (path: string) => {
    history.pushState({}, '', path);
    setPage(path);
    setMenu(false);
    scrollTo(0, 0);
  };

  const googleSuccess = useCallback((result: { token: string; user: User }) => {
    localStorage.setItem('souqhub_token', result.token);
    localStorage.setItem('souqhub_user', JSON.stringify(result.user));
    setUser(result.user);
    setSignedIn(true);
    setSessionLoading(false);
    setSessionError('');
    setProfileOpen(false);
    const path =
      loginDestination.current ||
      (['admin', 'moderator', 'finance'].includes(result.user.role)
        ? '/admin'
        : result.user.role === 'seller' || result.user.role === 'collaborator'
        ? '/seller'
        : location.pathname === '/devenir-vendeur'
        ? '/devenir-vendeur'
        : '/');
    loginDestination.current = null;
    history.pushState({}, '', path);
    setPage(path);
    scrollTo(0, 0);
  }, []);

  const addToBag = (product: Product, button: HTMLButtonElement) => {
    setCart((current) => [...current, product]);
    setAnnouncement(`${product.name} ${t('collection.added_announcement')}`);
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const target = bagRef.current;
    if (!target) return;
    const start = button.getBoundingClientRect();
    const end = target.getBoundingClientRect();
    const flyer = document.createElement('img');
    flyer.src = product.image;
    flyer.alt = '';
    flyer.className = 'flying-product';
    flyer.setAttribute('aria-hidden', 'true');
    flyer.style.left = `${start.left + start.width / 2 - 28}px`;
    flyer.style.top = `${start.top - 36}px`;
    document.body.append(flyer);
    const dx = end.left + end.width / 2 - (start.left + start.width / 2);
    const dy = end.top + end.height / 2 - (start.top - 8);
    const motion = flyer.animate(
      [
        { transform: 'translate(0,0) scale(1) rotate(-5deg)', opacity: 1 },
        { transform: `translate(${dx * 0.55}px,${dy * 0.55 - 90}px) scale(.7) rotate(12deg)`, opacity: 1, offset: 0.55 },
        { transform: `translate(${dx}px,${dy}px) scale(.1) rotate(25deg)`, opacity: 0 },
      ],
      { duration: 850, easing: 'cubic-bezier(.22,.8,.3,1)' }
    );
    void motion.finished
      .then(() => {
        target.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.18)' }, { transform: 'scale(1)' }], {
          duration: 330,
          easing: 'ease-out',
        });
      })
      .catch(() => {})
      .finally(() => flyer.remove());
  };

  const logout = async () => {
    try {
      await post('/auth/logout', {});
    } catch {
      /* Clear the local session even if the server is unavailable. */
    }
    localStorage.removeItem('souqhub_token');
    localStorage.removeItem('souqhub_user');
    setUser(null);
    setSignedIn(false);
    go('/');
  };

  const shop = () => {
    if (page !== '/') {
      go('/');
      setTimeout(() => document.getElementById('collection')?.scrollIntoView({ behavior: 'smooth' }), 30);
    } else {
      document.getElementById('collection')?.scrollIntoView({ behavior: 'smooth' });
    }
  };

  const isSeller = user?.role === 'seller';
  const isCollaborator = user?.role === 'collaborator';
  const canAccessSeller = isSeller || isCollaborator;
  const isOperator = !!user && ['admin', 'moderator', 'finance'].includes(user.role);
  const isBuyer = user?.role === 'buyer';
  const canShop = !signedIn || isBuyer;
  const shown = products;

  const moveCarousel = useCallback((direction: number) => {
    const rail = carouselRef.current;
    const cards = rail?.querySelectorAll<HTMLElement>('.product');
    if (!rail || !cards?.length) return;
    const cardWidth = cards[0].getBoundingClientRect().width;
    const gap = parseFloat(getComputedStyle(rail).columnGap) || 0;
    const visible = Math.max(1, Math.floor((rail.clientWidth + gap) / (cardWidth + gap)));
    const last = Math.max(0, cards.length - visible);
    if (!last) return;
    carouselIndex.current = direction > 0
      ? (carouselIndex.current >= last ? 0 : carouselIndex.current + 1)
      : (carouselIndex.current <= 0 ? last : carouselIndex.current - 1);
    const card = cards[carouselIndex.current].getBoundingClientRect();
    const bounds = rail.getBoundingClientRect();
    const delta = lang === 'ar' ? card.right - bounds.right : card.left - bounds.left;
    rail.scrollBy({ left: delta, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  }, [lang]);

  useEffect(() => {
    carouselIndex.current = 0;
    carouselRef.current?.scrollTo({ left: 0, behavior: 'auto' });
  }, [products, lang]);

  useEffect(() => {
    if (page !== '/' || carouselPaused || products.length < 2 || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const timer = window.setInterval(() => {
      const rail = carouselRef.current;
      if (document.hidden || !rail || rail.matches(':hover') || rail.contains(document.activeElement)) return;
      const bounds = rail.getBoundingClientRect();
      if (bounds.bottom > 0 && bounds.top < window.innerHeight) moveCarousel(1);
    }, 4800);
    return () => window.clearInterval(timer);
  }, [carouselPaused, moveCarousel, page, products.length]);

  return (
    <>
      <div className="cursor" style={{ left: cursor.x, top: cursor.y }} aria-hidden="true" />
      <Marquee kind="announcement" items={[t('announce.1'), t('announce.2'), t('announce.3')]} />
      <header>
        <button className="mobile-icon" onClick={() => setMenu(!menu)} aria-label={t('nav.open_menu')}>
          <Menu />
        </button>
        <button className="brand" onClick={() => go('/')} aria-label="SouqHub">
          souq<span>hub</span>
        </button>
        <nav className={menu ? 'open' : ''}>
          <button onClick={() => { setCategory('All finds'); shop(); }}>{t('nav.all')}</button>
          <button onClick={() => { setCategory('Home & living'); shop(); }}>{t('nav.home')}</button>
          <button onClick={() => { setCategory('Accessories'); shop(); }}>{t('nav.accessories')}</button>
          <button onClick={() => { setCategory('Beauty & care'); shop(); }}>{t('nav.beauty')}</button>
        </nav>
        <div className="header-actions">
          <div className="lang-switch" role="group" aria-label={t('nav.lang_label')}>
            <button type="button" className={lang === 'fr' ? 'active' : ''} onClick={() => setLang('fr')}>
              FR
            </button>
            <button type="button" className={lang === 'ar' ? 'active' : ''} onClick={() => setLang('ar')}>
              العربية
            </button>
          </div>
          <button className="icon" aria-label={t('nav.search')} onClick={() => setSearch(!search)}>
            <Search size={20} />
          </button>
          <button
            ref={profileRef}
            className="icon profile-trigger"
            aria-label={t('nav.account')}
            aria-expanded={profileOpen}
            onClick={() => setProfileOpen(!profileOpen)}
          >
            <UserRound size={20} />
          </button>
          {canShop && (
            <button ref={bagRef} className="bag" onClick={() => setBag(true)} aria-label={`${t('bag.title')}, ${cart.length}`}>
              <ShoppingBag size={19} />
              <span>{cart.length}</span>
            </button>
          )}
        </div>
      </header>

      {search && (
        <div className="search-wrap">
          <div className="searchbar">
            <Search size={19} />
            <input autoFocus placeholder={t('search.placeholder')} value={query} onChange={(e) => setQuery(e.target.value)} />
            <button
              onClick={() => {
                setSearch(false);
                shop();
              }}
            >
              {t('search.see_results')} <ArrowRight size={16} />
            </button>
            <button aria-label={t('search.close')} onClick={() => setSearch(false)}>
              <X size={18} />
            </button>
          </div>
          {suggestions.length > 0 && (
            <div className="search-suggestions">
              <span className="eyebrow">{t('search.suggestions')}</span>
              {suggestions.map((s) => (
                <button
                  key={s.id}
                  onClick={() => {
                    setSearch(false);
                    go(`/product/${s.id}`);
                  }}
                >
                  <span>{s.name}</span>
                  <small>
                    {s.maker} · {money(s.price_centimes)}
                  </small>
                </button>
              ))}
            </div>
          )}
        </div>
      )}

      {page === '/login' || page === '/register' ? (
        <main className="login-page">
          <button className="back" onClick={() => go('/')}>
            <ArrowLeft size={16} /> {t('auth.back')}
          </button>
          <div className="login-layout">
            <div>
              <span className="eyebrow">{t('auth.eyebrow')}</span>
              <h1>
                {t('auth.welcome_1')}
                <br />
                <em>{t('auth.welcome_2')}</em>
              </h1>
              <p>{t('auth.lead')}</p>
              <div className="login-google">
                <GoogleSignIn onSuccess={googleSuccess} />
              </div>
            </div>
            <div className="login-art">
              <span>{t('auth.art_tag')}</span>
              <p>
                {t('auth.art_1')}
                <br />
                <em>{t('auth.art_2')}</em>
              </p>
            </div>
          </div>
        </main>
      ) : page === '/checkout' ? (
        signedIn && !isBuyer ? (
          <main className="simple-page">
            <span className="eyebrow">SOUQHUB</span>
            <h1>{t('rbac.restricted_title')}</h1>
            <p>{t('rbac.buyer_only')}</p>
            <button className="primary" onClick={() => go(isOperator ? '/admin' : canAccessSeller ? '/seller' : '/')}>
              {isOperator ? t('rbac.go_backoffice') : canAccessSeller ? t('rbac.go_seller') : t('rbac.go_home')} <ArrowRight size={17} />
            </button>
          </main>
        ) : (
          <Checkout
            cart={cart}
            signedIn={signedIn}
            loadingSession={sessionLoading}
            go={go}
            editCart={() => setBag(true)}
            onClearCart={() => setCart([])}
            signIn={() => {
              loginDestination.current = '/checkout';
              go('/login');
            }}
          />
        )
      ) : page === '/devenir-vendeur' ? (
        <main className="seller-landing">
          <div className="seller-intro">
            <span className="eyebrow">{t('onb.eyebrow')}</span>
            <h1>
              {t('onb.hero_1')}
              <br />
              {t('onb.hero_2')}
              <br />
              <em>{t('onb.hero_3')}</em>
            </h1>
            <p>{t('onb.hero_lead')}</p>
            <span className="seller-index">{t('onb.index')}</span>
          </div>
          <div className="seller-content">
            {sessionLoading ? (
              <p>{t('profile.checking')}</p>
            ) : sessionError ? (
              <p role="alert">{sessionError}</p>
            ) : !signedIn ? (
              <section className="seller-signin">
                <span className="eyebrow">01</span>
                <h2>{t('profile.title_out')}</h2>
                <p>{t('profile.lead_out')}</p>
                <GoogleSignIn onSuccess={googleSuccess} />
              </section>
            ) : isBuyer ? (
              <SellerApplication />
            ) : canAccessSeller ? (
              <section className="seller-signin">
                <h2>{t('profile.seller_space')}</h2>
                <button className="primary" onClick={() => go('/seller')}>
                  {t('profile.seller_space')} <ArrowRight size={16} />
                </button>
              </section>
            ) : (
              <section className="seller-signin">
                <h2>{t('rbac.restricted_title')}</h2>
                <p>{t('rbac.buyer_only')}</p>
                <button className="primary" onClick={() => go(isOperator ? '/admin' : '/')}>
                  {isOperator ? t('rbac.go_backoffice') : t('rbac.go_home')} <ArrowRight size={16} />
                </button>
              </section>
            )}
          </div>
        </main>
      ) : /^\/product\/\d+$/.test(page) ? (
        <ProductDetail id={Number(page.split('/')[2])} go={go} add={addToBag} canShop={canShop} />
      ) : page === '/seller' || page === '/admin' || page === '/orders' ? (
        sessionLoading ? (
          <main className="simple-page">
            <p>{t('profile.checking')}</p>
          </main>
        ) : sessionError ? (
          <main className="simple-page">
            <p role="alert">{sessionError}</p>
            <button className="primary" onClick={() => location.reload()}>
              {t('ws.refresh')}
            </button>
          </main>
        ) : signedIn && ((page === '/seller' && !canAccessSeller) || (page === '/admin' && !isOperator) || (page === '/orders' && !isBuyer)) ? (
          <main className="simple-page">
            <span className="eyebrow">SOUQHUB</span>
            <h1>{t('rbac.restricted_title')}</h1>
            <p>{page === '/seller' ? t('rbac.seller_only') : page === '/admin' ? t('rbac.admin_only') : t('rbac.buyer_only')}</p>
            <button
              className="primary"
              onClick={() =>
                go(
                  isOperator
                    ? '/admin'
                    : canAccessSeller
                    ? '/seller'
                    : page === '/seller'
                    ? '/devenir-vendeur'
                    : '/'
                )
              }
            >
              {isOperator
                ? t('rbac.go_backoffice')
                : canAccessSeller
                ? t('rbac.go_seller')
                : page === '/seller'
                ? t('profile.become_seller')
                : t('rbac.go_home')}{' '}
              <ArrowRight size={17} />
            </button>
          </main>
        ) : (
          <Workspace
            area={page.slice(1) as 'seller' | 'admin' | 'orders'}
            go={go}
            canModerate={!!user && ['admin', 'moderator'].includes(user.role)}
            userRole={user?.role || ''}
            sellerPermission={user?.seller_permission || (isSeller ? 'owner' : null)}
          />
        )
      ) : (
        <main>
          <section className="hero">
            <div className="hero-copy">
              <div className="eyebrow">
                <span className="dot" /> {t('hero.eyebrow')} <span className="hero-no">{t('hero.edition')}</span>
              </div>
              <h1>
                {t('hero.title_1')}
                <br />
                <em>{t('hero.title_2')}</em>
              </h1>
              <p>{t('hero.lead')}</p>
              <div className="hero-buttons">
                <button className="primary" onClick={shop}>
                  {t('hero.cta')} <ArrowRight size={18} />
                </button>
                <button className="text-link" onClick={() => document.getElementById('story')?.scrollIntoView({ behavior: 'smooth' })}>
                  {t('hero.story_cta')} <ArrowDown size={15} />
                </button>
              </div>
              <div className="hero-categories" aria-label={t('nav.all')}>
                {categories.map((c) => (
                  <button key={c} onClick={() => { setCategory(c); shop(); }}>{t(categoryKeys[c])}</button>
                ))}
              </div>
            </div>
            <div className="hero-objects" aria-hidden="true">
              <img className="hero-object hero-object-vase" src="/images/heritage-vase.png" alt="" />
              <img className="hero-object hero-object-textile" src="/images/heritage-textile.png" alt="" />
              <img className="hero-object hero-object-bottle" src="/images/heritage-bottle.png" alt="" />
            </div>
          </section>

          <Marquee kind="ticker" items={[t('ticker.1'), t('ticker.2'), t('ticker.3'), t('ticker.4')]} />

          <section className="collection section" id="collection">
            <div className="section-top">
              <div>
                <span className="eyebrow">{t('collection.eyebrow')}</span>
                <h2>
                  {t('collection.title_1')} <em>{t('collection.title_2')}</em>
                </h2>
                <p>{t('collection.lead')}</p>
              </div>
              <div className="collection-controls">
                <button className="underlined" onClick={() => setCategory('All finds')}>
                  {t('nav.all')} <ArrowUpRight size={17} />
                </button>
                {shown.length > 1 && <div className="carousel-controls" aria-label={t('carousel.label')}>
                  <button type="button" onClick={() => moveCarousel(-1)} aria-label={t('carousel.previous')}><ArrowLeft size={16} /></button>
                  <button type="button" onClick={() => setCarouselPaused(!carouselPaused)} aria-label={t(carouselPaused ? 'carousel.play' : 'carousel.pause')} aria-pressed={carouselPaused}>{carouselPaused ? <Play size={14} /> : <Pause size={14} />}</button>
                  <button type="button" onClick={() => moveCarousel(1)} aria-label={t('carousel.next')}><ArrowRight size={16} /></button>
                </div>}
              </div>
            </div>

            <div className="filters" aria-label={t('nav.all')}>
              {categories.map((c) => (
                <button className={category === c ? 'active' : ''} key={c} onClick={() => setCategory(c)}>
                  {t(categoryKeys[c])}
                </button>
              ))}
              <div className="filters-right">
                <select className="sort-select" value={sort} onChange={(e) => setSort(e.target.value)} aria-label={t('collection.sort_relevance')}>
                  <option value="relevance">{t('collection.sort_relevance')}</option>
                  <option value="price_asc">{t('collection.sort_price_asc')}</option>
                  <option value="price_desc">{t('collection.sort_price_desc')}</option>
                  <option value="newest">{t('collection.sort_newest')}</option>
                </select>
                <span>
                  {String(shown.length).padStart(2, '0')} {t('collection.products_count')} <ChevronDown size={14} />
                </span>
              </div>
            </div>

            <div className="products" ref={carouselRef} role="region" aria-label={t('carousel.label')} tabIndex={0}>
              {shown.map((p) => (
                <article className="product" key={p.id}>
                  <div className="product-image">
                    <button className="product-open" onClick={() => go(`/product/${p.id}`)} aria-label={p.name}>
                      <img src={p.image} alt="" />
                    </button>
                    {p.badge && <span className="badge">{p.badge}</span>}
                    <button
                      className={'favorite ' + (liked.includes(p.id) ? 'selected' : '')}
                      aria-label={p.name}
                      onClick={() => setLiked(liked.includes(p.id) ? liked.filter((i) => i !== p.id) : [...liked, p.id])}
                    >
                      <Heart size={18} fill={liked.includes(p.id) ? 'currentColor' : 'none'} />
                    </button>
                    {canShop && (
                      <button className="quick-add" onClick={(e) => addToBag(p, e.currentTarget)}>
                        {t('collection.add_to_bag')} <span>+</span>
                      </button>
                    )}
                  </div>
                  <div className="product-meta">
                    <div>
                      <small>{p.maker}</small>
                      <h3>
                        <button className="product-name" onClick={() => go(`/product/${p.id}`)}>
                          {p.name}
                        </button>
                      </h3>
                    </div>
                    <strong>{money(p.price)}</strong>
                  </div>
                  <button className="product-review-link" onClick={() => setReviewProduct(p)}>
                    {t('collection.see_reviews')} ↗
                  </button>
                </article>
              ))}
            </div>

            {catalogError ? (
              <p className="empty" role="alert">
                {catalogError}
              </p>
            ) : (
              shown.length === 0 && <p className="empty">{t('collection.empty')}</p>
            )}

            {lastProductPage > 1 && (
              <div className="pagination">
                <button disabled={productPage <= 1} onClick={() => setProductPage(productPage - 1)}>
                  ← {t('collection.prev')}
                </button>
                <span>
                  {t('collection.page')} {productPage} · {lastProductPage}
                </span>
                <button disabled={productPage >= lastProductPage} onClick={() => setProductPage(productPage + 1)}>
                  {t('collection.next')} →
                </button>
              </div>
            )}
          </section>

          <section className="story section" id="story">
            <div className="story-image">
              <img src="/images/heritage-story.png" alt={t('story.image_alt')} />
              <div className="story-note">
                {t('story.note_1')}
                <br />
                <em>{t('story.note_2')}</em>
              </div>
            </div>
            <div className="story-copy">
              <span className="eyebrow">{t('story.eyebrow')}</span>
              <h2>
                {t('story.title_1')}
                <br />
                <em>{t('story.title_2')}</em>
              </h2>
              <p>{t('story.body')}</p>
              <button className="primary" onClick={shop}>
                {t('story.cta')} <ArrowRight size={17} />
              </button>
              <div className="story-index">
                {t('story.idx_1')} <span>{t('story.idx_2')}</span>
              </div>
            </div>
          </section>

          <section className="closing">
            <div>
              <span className="closing-kicker">{t('closing.eyebrow')}</span>
              <h2>
                {t('closing.title_1')}
                <br />
                <em>{t('closing.title_2')}</em>
              </h2>
            </div>
            <button onClick={shop}>
              {t('closing.cta')} <ArrowUpRight size={18} />
            </button>
          </section>
        </main>
      )}

      {reviewProduct && (
        <div className="review-overlay" onClick={() => setReviewProduct(null)}>
          <section className="review-dialog" role="dialog" aria-modal="true" aria-labelledby="reviews-title" onClick={(e) => e.stopPropagation()}>
            <button className="profile-close" aria-label={t('profile.close')} onClick={() => setReviewProduct(null)}>
              <X size={19} />
            </button>
            <span className="eyebrow">{t('reviews.title')}</span>
            <h2 id="reviews-title">{reviewProduct.name}</h2>
            <Reviews variantId={reviewProduct.id} />
          </section>
        </div>
      )}

      {profileOpen && (
        <div className="profile-backdrop" onClick={() => setProfileOpen(false)}>
          <section className="profile-popover" role="dialog" aria-modal="true" aria-labelledby="profile-title" onClick={(e) => e.stopPropagation()}>
            <button className="profile-close" aria-label={t('profile.close')} onClick={() => setProfileOpen(false)}>
              <X size={19} />
            </button>
            <span className="eyebrow">{t('auth.eyebrow')}</span>
            <h2 id="profile-title">{signedIn ? t('profile.title_in') : t('profile.title_out')}</h2>
            <p>{signedIn ? t('profile.lead_in') : t('profile.lead_out')}</p>
            {sessionLoading ? (
              <p>{t('profile.checking')}</p>
            ) : sessionError ? (
              <p role="alert">{sessionError}</p>
            ) : signedIn ? (
              <>
                <div className="profile-actions">
                  {isBuyer && (
                    <>
                      <button
                        onClick={() => {
                          setProfileOpen(false);
                          go('/orders');
                        }}
                      >
                        <ShoppingBag size={18} /> {t('profile.orders')} <ArrowUpRight size={15} />
                      </button>
                      <button
                        onClick={() => {
                          setProfileOpen(false);
                          go('/devenir-vendeur');
                        }}
                      >
                        <UserRound size={18} /> {t('profile.become_seller')} <ArrowUpRight size={15} />
                      </button>
                    </>
                  )}
                  {canAccessSeller && (
                    <button
                      onClick={() => {
                        setProfileOpen(false);
                        go('/seller');
                      }}
                    >
                      <UserRound size={18} /> {t('profile.seller_space')} <ArrowUpRight size={15} />
                    </button>
                  )}
                  {isOperator && (
                    <button
                      onClick={() => {
                        setProfileOpen(false);
                        go('/admin');
                      }}
                    >
                      <UserRound size={18} /> {t('profile.backoffice')} <ArrowUpRight size={15} />
                    </button>
                  )}
                </div>
                <button
                  className="profile-signout"
                  onClick={() => {
                    setProfileOpen(false);
                    void logout();
                  }}
                >
                  {t('profile.signout')}
                </button>
              </>
            ) : (
              <>
                <GoogleSignIn onSuccess={googleSuccess} />
                <div className="profile-actions">
                  <button
                    onClick={() => {
                      setProfileOpen(false);
                      go('/login');
                    }}
                  >
                    <UserRound size={18} /> {t('nav.account')} <ArrowUpRight size={15} />
                  </button>
                </div>
              </>
            )}
          </section>
        </div>
      )}

      <div className="visually-hidden" aria-live="polite">
        {announcement}
      </div>

      <footer className="site-footer">
        <div className="footer-layout">
          <div className="footer-intro">
            <span className="footer-label">{t('footer.overline')}</span>
            <p>{t('footer.about_text')}</p>
            <button className="footer-back-top" onClick={() => window.scrollTo({ top: 0, behavior: 'smooth' })}>
              {t('footer.back_top')} <ArrowUpRight size={15} />
            </button>
          </div>
          <div className="footer-column">
            <strong>{t('footer.explore')}</strong>
            {categories.map((c) => (
              <button key={c} onClick={() => { setCategory(c); shop(); }}>{t(categoryKeys[c])}</button>
            ))}
          </div>
          <div className="footer-column">
            <strong>{t('footer.community')}</strong>
            {!isOperator && !isCollaborator && (
              <button onClick={() => go(isSeller ? '/seller' : '/devenir-vendeur')}>
                {isSeller ? t('profile.seller_space') : t('profile.become_seller')}
              </button>
            )}
            {isCollaborator && <button onClick={() => go('/seller')}>{t('profile.seller_space')}</button>}
            {isOperator && <button onClick={() => go('/admin')}>{t('profile.backoffice')}</button>}
            <button onClick={() => {
              if (signedIn) { window.scrollTo({ top: 0, behavior: 'smooth' }); setProfileOpen(true); }
              else go('/login');
            }}>{t('nav.account')}</button>
            <button onClick={() => go('/orders')}>{t('profile.orders')}</button>
          </div>
        </div>
        <div className="footer-signature">
          <button className="brand" onClick={() => go('/')} aria-label="SouqHub">souq<span>hub</span>.</button>
          <span>{t('footer.signature')}</span>
        </div>
        <div className="footer-bottom">
          <span>{t('footer.rights').replace('2026', String(new Date().getFullYear()))}</span>
          <span>{t('footer.crafted')}</span>
        </div>
      </footer>

      {bag && canShop && (
        <div className="overlay" onClick={() => setBag(false)}>
          <aside className="drawer" onClick={(e) => e.stopPropagation()}>
            <div className="drawer-head">
              <div>
                <span className="eyebrow">{t('bag.eyebrow')}</span>
                <h2>
                  {t('bag.title')} <em>({cart.length})</em>
                </h2>
              </div>
              <button aria-label={t('bag.close')} onClick={() => setBag(false)}>
                <X />
              </button>
            </div>
            {cart.length === 0 ? (
              <div className="empty-bag">
                <ShoppingBag size={28} />
                <h3>{t('bag.empty_title')}</h3>
                <p>{t('bag.empty_lead')}</p>
                <button
                  className="primary"
                  onClick={() => {
                    setBag(false);
                    shop();
                  }}
                >
                  {t('hero.cta')} <ArrowRight size={17} />
                </button>
              </div>
            ) : (
              <>
                <div className="cart-items">
                  {cart.map((p, i) => (
                    <div className="cart-item" key={i}>
                      <img src={p.image} alt="" />
                      <div>
                        <small>{p.maker}</small>
                        <h3>{p.name}</h3>
                        <strong>{money(p.price)}</strong>
                        <button onClick={() => setCart(cart.filter((_, index) => index !== i))}>{t('bag.remove')}</button>
                      </div>
                    </div>
                  ))}
                </div>
                <div className="cart-total">
                  <div>
                    <span>{t('bag.subtotal')}</span>
                    <strong>{money(cart.reduce((sum, p) => sum + p.price, 0))}</strong>
                  </div>
                  <p>{t('bag.shipping_note')}</p>
                  <button
                    className="primary"
                    onClick={() => {
                      setBag(false);
                      go('/checkout');
                    }}
                  >
                    {t('bag.checkout')} <ArrowRight size={17} />
                  </button>
                </div>
              </>
            )}
          </aside>
        </div>
      )}
    </>
  );
}

createRoot(document.getElementById('root')!).render(
  <React.StrictMode>
    <I18nProvider>
      <App />
    </I18nProvider>
  </React.StrictMode>
);
