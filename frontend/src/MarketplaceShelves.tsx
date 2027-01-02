import { useEffect, useState } from 'react';
import { ArrowRight } from 'lucide-react';
import { imageSource, request } from './api';
import { useI18n } from './i18n';

type Category = { id: number; name: string; slug: string };
type Product = { id: number; name: string; maker: string; category: string; price_centimes: number; image: string | null };
type CartProduct = { id: number; name: string; maker: string; category: string; price: number; image: string };
type Shelf = { category: Category; products: Product[] };

export function MarketplaceShelves({ categories, labels, open, browse, add, canShop }: {
  categories: Category[];
  labels: Record<string, string>;
  open: (path: string) => void;
  browse: (slug: string) => void;
  add: (product: CartProduct, button: HTMLButtonElement) => void;
  canShop: boolean;
}) {
  const { t, money } = useI18n();
  const [shelves, setShelves] = useState<Shelf[]>([]);
  useEffect(() => {
    let active = true;
    const selected = ['electronics', 'fashion'].flatMap((slug) => categories.filter((category) => category.slug === slug));
    Promise.all(selected.map(async (category) => {
      try {
        const result = await request<{ data: Product[] }>(`/products?category=${encodeURIComponent(category.slug)}&per_page=5`);
        return { category, products: result.data };
      } catch {
        return { category, products: [] };
      }
    })).then((results) => { if (active) setShelves(results.filter((shelf) => shelf.products.length > 0)); });
    return () => { active = false; };
  }, [categories]);

  return <div className="market-shelves">{shelves.map(({ category, products }) => (
    <section className="market-shelf" key={category.id}>
      <div className="market-shelf-head">
        <h2>{labels[category.slug] ? t(labels[category.slug]) : category.name}</h2>
        <button onClick={() => browse(category.slug)}>{t('nav.all')} <ArrowRight size={16} /></button>
      </div>
      <div className="products">
        {products.map((product) => {
          const image = imageSource(product.image);
          return <article className="product" key={product.id}>
            <div className="product-image">
              <button className="product-open" onClick={() => open(`/product/${product.id}`)} aria-label={product.name}><img src={image} alt="" loading="lazy" /></button>
              {canShop && <button className="quick-add" onClick={(event) => add({ id: product.id, name: product.name, maker: product.maker, category: product.category, price: product.price_centimes, image }, event.currentTarget)}>{t('collection.add_to_bag')} <span>+</span></button>}
            </div>
            <div className="product-meta"><div><small>{product.maker}</small><h3><button className="product-name" onClick={() => open(`/product/${product.id}`)}>{product.name}</button></h3></div><strong>{money(product.price_centimes)}</strong></div>
          </article>;
        })}
      </div>
    </section>
  ))}</div>;
}
