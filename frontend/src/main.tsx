import React, { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { ArrowLeft, ArrowRight, ArrowUpRight, ChevronDown, Heart, LayoutGrid, Menu, Package, Pause, Play, Search, ShoppingBag, Store, UserRound, X } from 'lucide-react';
import './style.css';
import './ui-polish.css';
import './marketplace-design.css';
import './reference-design.css';
import { ApiError, imageSource, post, request, token, type User } from './api';
import { Workspace } from './Workspace';
import { GoogleSignIn } from './GoogleSignIn';
import { EmailAuth } from './EmailAuth';
import { PasswordRecovery } from './PasswordRecovery';
import { MarketplaceShelves } from './MarketplaceShelves';
import { Reviews } from './Reviews';
import { ProductDetail } from './ProductDetail';
import { SellerApplication } from './SellerApplication';
import { Checkout } from './Checkout';
import { Marquee } from './Marquee';
import { I18nProvider, useI18n } from './i18n';

type Product = { id: number; name: string; maker: string; category: string; price: number; image: string; badge?: string };
type CatalogItem = { id: number; name: string; maker: string; category: string; price_centimes: number; image: string };
type Suggestion = { id: number; name: string; category: string; maker: string; price_centimes: number };
type CatalogCategory = { id: number; slug: string; name: string };

const categoryKeys: Record<string, string> = {
  'electronics': 'nav.electronics',
  'fashion': 'nav.fashion',
  'home-living': 'nav.home',
  'accessories': 'nav.accessories',
  'beauty-care': 'nav.beauty',
  'appliances': 'nav.appliances',
  'sports': 'nav.sports',
  'books': 'nav.books',
};
const categoryImages: Record<string, string> = {
  electronics: '/images/categories/electronics.webp',
  fashion: '/images/categories/fashion.webp',
  'home-living': '/images/categories/home-living.webp',
  'beauty-care': '/images/categories/beauty-care.webp',
  appliances: '/images/categories/appliances.webp',
  accessories: '/images/categories/accessories.webp',
  sports: '/images/categories/sports.webp',
  books: '/images/categories/books.webp',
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
  const [addedNotice, setAddedNotice] = useState<{ id: number; message: string } | null>(null);
  const bagRef = useRef<HTMLButtonElement>(null);
  const profileRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLButtonElement>(null);
  const [category, setCategory] = useState('');
  const [categories, setCategories] = useState<CatalogCategory[]>([]);
  const [sort, setSort] = useState('relevance');
  const [query, setQuery] = useState('');
  const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
  const [search, setSearch] = useState(false);
  const [menu, setMenu] = useState(false);
  const [categoryMotionPaused, setCategoryMotionPaused] = useState(false);
  const [sellerRegister, setSellerRegister] = useState(true);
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
    if (!addedNotice) return;
    const timer = window.setTimeout(() => setAddedNotice(null), 3500);
    return () => window.clearTimeout(timer);
  }, [addedNotice]);

  useEffect(() => {
    let active = true;
    request<CatalogCategory[]>('/categories').then((rows) => {
      if (active) setCategories(rows);
    }).catch(() => {
      if (active) setCategories([]);
    });
    return () => { active = false; };
  }, []);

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
      if (category) params.set('category', category);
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
    if (!menu) return;
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setMenu(false);
        menuRef.current?.focus();
      }
    };
    document.addEventListener('keydown', closeOnEscape);
    return () => document.removeEventListener('keydown', closeOnEscape);
  }, [menu]);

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
    const message = `${product.name} ${t('collection.added_announcement')}`;
    setAnnouncement(message);
    setAddedNotice({ id: Date.now(), message });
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
  const isAdmin = user?.role === 'admin';
  const isBuyer = user?.role === 'buyer';
  const canShop = !sessionLoading && !sessionError && (!signedIn || isBuyer);
  const storefrontReadOnly = isOperator || sessionLoading || !!sessionError;
  const shown = products;
  const showcaseCategories = [
    ...['electronics', 'fashion', 'home-living', 'beauty-care', 'appliances', 'accessories', 'sports', 'books']
      .flatMap((slug) => categories.filter((item) => item.slug === slug)),
    ...categories.filter((item) => !categoryKeys[item.slug]),
  ];
  const browseCategory = (slug: string) => {
    setCategory(categories.some((item) => item.slug === slug) ? slug : '');
    shop();
  };

  return (
    <>
      <div className="cursor" style={{ left: cursor.x, top: cursor.y }} aria-hidden="true" />
      <Marquee kind="announcement" items={[t('announce.1'), t('announce.2'), t('announce.3')]} />
      <header>
        <button ref={menuRef} className="mobile-icon" onClick={() => setMenu(!menu)} aria-label={t('nav.open_menu')} aria-expanded={menu} aria-controls="primary-navigation">
          <Menu />
        </button>
        <button className="brand" onClick={() => go('/')} aria-label="SouqHub">
          souq<span>hub</span>
        </button>
        <form className="header-search" role="search" onSubmit={(event) => { event.preventDefault(); setSearch(false); shop(); }}>
          <select aria-label={t('market.search_category')} value={category} onChange={(event) => setCategory(event.target.value)}>
            <option value="">{t('nav.all')}</option>
            {categories.map((c) => <option key={c.id} value={c.slug}>{categoryKeys[c.slug] ? t(categoryKeys[c.slug]) : c.name}</option>)}
          </select>
          <input aria-label={t('nav.search')} placeholder={t('search.placeholder')} value={query} onChange={(event) => setQuery(event.target.value)} />
          <button type="submit" aria-label={t('nav.search')}><Search size={19} /><span>{t('market.search')}</span></button>
        </form>
        <nav id="primary-navigation" className={menu ? 'open' : ''} aria-label={t('nav.all')}>
          <button onClick={() => { setCategory(''); shop(); }}>{t('nav.all')}</button>
          {categories.filter((c) => ['electronics', 'fashion', 'home-living', 'beauty-care', 'appliances'].includes(c.slug)).map((c) => (
            <button key={c.id} onClick={() => { setCategory(c.slug); shop(); }}>{categoryKeys[c.slug] ? t(categoryKeys[c.slug]) : c.name}</button>
          ))}
          {!isOperator && <button className="nav-seller" onClick={() => go(canAccessSeller ? '/seller' : '/devenir-vendeur')}>{canAccessSeller ? t('profile.seller_space') : t('profile.become_seller')}</button>}
        </nav>
        <div className="header-actions">
          {isAdmin && page !== '/admin' && <button className="header-backoffice" type="button" onClick={() => go('/admin')}>{t('profile.backoffice')}</button>}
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

      {['/login', '/register', '/forgot-password', '/reset-password'].includes(page) ? (
        <main className="login-page">
          <button className="back" onClick={() => go('/')}>
            <ArrowLeft size={16} /> {t('auth.back')}
          </button>
          <div className="login-layout">
            <div>
              <span className="eyebrow">{t('auth.eyebrow')}</span>
              <h1>{t(page === '/register' ? 'auth.create' : page === '/forgot-password' ? 'auth.forgot' : page === '/reset-password' ? 'auth.reset_submit' : 'auth.signin')}</h1>
              <p>{t('auth.email_lead')}</p>
              {page === '/login' && new URLSearchParams(location.search).get('verified') === '1' && <p className="auth-message" role="status">{t('auth.verified')}</p>}
              {page === '/forgot-password' || page === '/reset-password' ? <PasswordRecovery reset={page === '/reset-password'} go={go} /> : <EmailAuth register={page === '/register'} go={go} onSuccess={googleSuccess} />}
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
          </div>
          <div className="seller-content">
            {sessionLoading ? (
              <p>{t('profile.checking')}</p>
            ) : sessionError ? (
              <p role="alert">{sessionError}</p>
            ) : !signedIn ? (
              <section className="seller-signin">
                <span className="eyebrow">{t('onb.eyebrow')}</span>
                <h2>{t(sellerRegister ? 'onb.create_account' : 'auth.signin')}</h2>
                <p>{t('onb.account_lead')}</p>
                <EmailAuth register={sellerRegister} onSuccess={googleSuccess} go={(path) => {
                  if (path === '/register' || path === '/login') {
                    setSellerRegister(path === '/register');
                  } else {
                    loginDestination.current = '/devenir-vendeur';
                    go(path);
                  }
                }} />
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
        <ProductDetail id={Number(page.split('/')[2])} go={go} add={addToBag} canShop={canShop} readOnly={storefrontReadOnly} />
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
          <div className="campaign-layout">
          <section className="hero campaign-slide campaign-slide-0" aria-label={t('market.campaign_label')}>
            <div className="hero-copy">
              <div className="eyebrow">
                <span className="dot" /> {t('hero.eyebrow')} <span className="hero-no">{t('hero.edition')}</span>
              </div>
              <h1>
                {t('market.campaign_title')}
              </h1>
              <p>{t('hero.lead')}</p>
              <div className="hero-buttons">
                <button className="primary" onClick={() => browseCategory('')}>
                  {t('hero.cta')} <ArrowRight size={18} />
                </button>
              </div>
              <div className="hero-bottom">
                <p>
                  {t('hero.bottom_1')}
                  <br />
                  <strong>{t('hero.bottom_2')}</strong>
                </p>
              </div>
            </div>
            <div className="hero-image">
              <img src="/images/campaign-main.webp" alt="" />
              <div className="image-label">
                <span>{t('hero.image_label')}</span>
              </div>
            </div>
          </section>
          </div>

          {showcaseCategories.length > 0 && <section className="category-promos" aria-label={t('market.explore_categories')}>
            <div className="category-promos-heading">
              <h2>{t('market.explore_categories')}</h2>
              {showcaseCategories.length >= 4 && <button type="button" className="category-motion-toggle" onClick={() => setCategoryMotionPaused(!categoryMotionPaused)} aria-label={t(categoryMotionPaused ? 'market.resume_motion' : 'market.pause_motion')} aria-pressed={categoryMotionPaused}>
                {categoryMotionPaused ? <Play size={17} /> : <Pause size={17} />}
              </button>}
            </div>
            <div className="category-promos-viewport" tabIndex={0} aria-label={t('market.explore_categories')}>
              <div className={`category-promo-track ${categoryMotionPaused || showcaseCategories.length < 4 ? 'is-paused' : ''}`} dir="ltr">
                {(showcaseCategories.length >= 4 ? [0, 1] : [0]).map((copy) => <div className="category-promo-group" key={copy} aria-hidden={copy === 1 ? true : undefined}>
                  {showcaseCategories.map((item) => <button className={`category-promo promo-${item.slug}`} key={item.id} tabIndex={copy === 1 ? -1 : undefined} dir={lang === 'ar' ? 'rtl' : 'ltr'} style={{ '--category-image': `url('${categoryImages[item.slug] || '/images/placeholder.svg'}')` } as React.CSSProperties} onClick={() => browseCategory(item.slug)}>
                    <span>{t('market.discover')}</span>
                    <strong>{categoryKeys[item.slug] ? t(categoryKeys[item.slug]) : item.name}</strong>
                    <span>{t('market.explore')} <ArrowRight size={16} /></span>
                  </button>)}
                </div>)}
              </div>
            </div>
          </section>}

          <div className="market-benefits" aria-label={t('market.benefits')}>
            <div><LayoutGrid size={22} /><span>{t('market.category_choice')}</span></div>
            <div><Store size={22} /><span>{t('market.multiple_sellers')}</span></div>
            <div><ShoppingBag size={22} /><span>{t('market.one_bag')}</span></div>
            <div><Package size={22} /><span>{t('market.orders')}</span></div>
          </div>

          <section className="collection section" id="collection">
            <div className="section-top">
              <div>
                <span className="eyebrow">{t('collection.eyebrow')}</span>
                <h2>
                  {t('collection.title_1')} <em>{t('collection.title_2')}</em>
                </h2>
                <p>{t('collection.lead')}</p>
              </div>
              <button className="underlined" onClick={() => setCategory('')}>
                {t('nav.all')} <ArrowUpRight size={17} />
              </button>
            </div>

            <div className="filters" aria-label={t('nav.all')}>
              <button className={category === '' ? 'active' : ''} onClick={() => setCategory('')}>{t('nav.all')}</button>
              {categories.map((c) => (
                <button className={category === c.slug ? 'active' : ''} key={c.id} onClick={() => setCategory(c.slug)}>
                  {categoryKeys[c.slug] ? t(categoryKeys[c.slug]) : c.name}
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

            <div className="products">
              {shown.map((p) => (
                <article className="product" key={p.id}>
                  <div className="product-image">
                    <button className="product-open" onClick={() => go(`/product/${p.id}`)} aria-label={p.name}>
                      <img src={p.image} alt="" />
                    </button>
                    {p.badge && <span className="badge">{p.badge}</span>}
                    {!storefrontReadOnly && <button
                      className={'favorite ' + (liked.includes(p.id) ? 'selected' : '')}
                      aria-label={p.name}
                      onClick={() => setLiked(liked.includes(p.id) ? liked.filter((i) => i !== p.id) : [...liked, p.id])}
                    >
                      <Heart size={18} fill={liked.includes(p.id) ? 'currentColor' : 'none'} />
                    </button>}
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

          {!category && !query && <MarketplaceShelves categories={categories} labels={categoryKeys} open={go} browse={(slug) => { setCategory(slug); document.getElementById('collection')?.scrollIntoView({ behavior: 'smooth' }); }} add={addToBag} canShop={canShop} />}

          <section className="story section" id="story">
            <div className="story-image">
              <img src="/images/hero.jpg" alt={t('story.image_alt')} />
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
            </div>
          </section>

          {!isOperator && <section className="seller-callout">
            <div>
              <span>{t('market.seller_eyebrow')}</span>
              <h2>{t('market.seller_title')}</h2>
              <p>{t('market.seller_body')}</p>
              <button className="primary" onClick={() => go(canAccessSeller ? '/seller' : '/devenir-vendeur')}>{canAccessSeller ? t('profile.seller_space') : t('profile.become_seller')} <ArrowRight size={16} /></button>
            </div>
          </section>}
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
            <Reviews variantId={reviewProduct.id} readOnly={storefrontReadOnly} />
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
              <EmailAuth register={false} onSuccess={googleSuccess} go={(path) => {
                setProfileOpen(false);
                go(path);
              }} />
            )}
          </section>
        </div>
      )}

      <div className="visually-hidden" aria-live="polite">
        {announcement}
      </div>
      {addedNotice && <div className="cart-added-notice" aria-hidden="true">{addedNotice.message}</div>}

      <footer>
        <div>
          <button className="brand" onClick={() => go('/')}>
            souq<span>hub</span>
          </button>
          <p>{t('footer.tagline')}</p>
        </div>
        <div>
          <strong>{t('footer.explore')}</strong>
          <button onClick={shop}>{t('nav.all')}</button>
          {!isOperator && !isCollaborator && (
            <button onClick={() => go(isSeller ? '/seller' : '/devenir-vendeur')}>
              {isSeller ? t('profile.seller_space') : t('profile.become_seller')}
            </button>
          )}
          {isCollaborator && <button onClick={() => go('/seller')}>{t('profile.seller_space')}</button>}
          {isOperator && <button onClick={() => go('/admin')}>{t('profile.backoffice')}</button>}
        </div>
        <div>
          <strong>{t('market.explore_categories')}</strong>
          {showcaseCategories.slice(0, 5).map((item) => <button key={item.id} onClick={() => browseCategory(item.slug)}>{categoryKeys[item.slug] ? t(categoryKeys[item.slug]) : item.name}</button>)}
        </div>
        <div>
          <strong>{t('footer.about')}</strong>
          <p>{t('footer.about_text')}</p>
        </div>
        <div>
          <strong>{t('nav.account')}</strong>
          <button onClick={() => signedIn ? setProfileOpen(true) : go('/login')}>{t('nav.account')}</button>
          <button onClick={() => go('/orders')}>{t('profile.orders')}</button>
        </div>
        <div className="footer-bottom">
          {t('footer.rights')} <span>{t('footer.crafted')}</span>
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
                  {[...new Map(cart.map((product) => [product.id, product])).values()].map((p) => (
                    <div className="cart-item" key={p.id}>
                      <img src={p.image} alt="" />
                      <div className="cart-item-details">
                        <small>{p.maker}</small>
                        <h3>{p.name}</h3>
                        <div className="cart-item-price-row">
                        <strong>{money(p.price)}</strong>
                        <div className="cart-quantity" role="group" aria-label={`${t('bag.quantity')}: ${p.name}`}>
                          <button type="button" aria-label={`${t('bag.decrease')}: ${p.name}`} onClick={() => setCart((current) => { const index = current.findIndex((item) => item.id === p.id); return index < 0 ? current : current.filter((_, i) => i !== index); })}>−</button>
                          <span>{cart.filter((item) => item.id === p.id).length}</span>
                          <button type="button" aria-label={`${t('bag.increase')}: ${p.name}`} disabled={cart.filter((item) => item.id === p.id).length >= 100} onClick={() => setCart((current) => [...current, p])}>+</button>
                        </div>
                        </div>
                        <button onClick={() => setCart((current) => current.filter((item) => item.id !== p.id))}>{t('bag.remove')}</button>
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
