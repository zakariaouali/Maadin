import { DEFAULT_OG_IMAGES } from "@/lib/seo";
import { getTranslations } from "next-intl/server";
import { Link, redirect } from "@/i18n/navigation";
import { Suspense } from "react";
import Image from "next/image";
import { getImageUrl } from "@/lib/image";
import { ProductCard, EmptyState } from "@/components/ui";
import { ProductFilters } from "@/components/shop/ProductFilters";
import type { Metadata } from "next";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api";
const SITE_URL = process.env.NEXT_PUBLIC_SITE_URL ?? "http://localhost:3000";

interface Product {
  id: number;
  name: string;
  slug: string;
  price: string;
  price_max?: string | null;
  sold_per_metre?: boolean; price_is_from?: boolean;
  rating: string;
  stock_quantity: number;
  is_made_to_order?: boolean;
  primary_image?: { image_path: string };
  seller?: { id: number; store_name: string; store_slug: string; logo_path: string | null };
  category?: { name: string; localised_name?: string };
}

interface Category {
  id: number;
  icon_path?: string | null;
  slug?: string;
  children?: Category[];
  name: string;
  localised_name: string;
}

async function fetchProducts(p: {
  category_id?: string;
  search?: string;
  sort?: string;
  locale?: string;
  page?: number;
  perPage?: number;
  min_price?: string;
  max_price?: string;
}): Promise<{ products: Product[]; lastPage: number; total: number }> {
  try {
    const q = new URLSearchParams();
    if (p.category_id) q.set("category_id", p.category_id);
    if (p.search) q.set("search", p.search);
    if (p.sort) q.set("sort", p.sort);
    if (p.min_price) q.set("min_price", p.min_price);
    if (p.max_price) q.set("max_price", p.max_price);
    if (p.locale) q.set("locale", p.locale);
    q.set("per_page", String(p.perPage ?? 24));
    if (p.page && p.page > 1) q.set("page", String(p.page));
    const res = await fetch(`${API_URL}/products?${q}`, { next: { revalidate: 30 } });
    if (!res.ok) return { products: [], lastPage: 1, total: 0 };
    const data = await res.json();
    return { products: data.data ?? [], lastPage: data.last_page ?? 1, total: data.total ?? 0 };
  } catch {
    return { products: [], lastPage: 1, total: 0 };
  }
}

async function fetchCategories(locale: string): Promise<Category[]> {
  try {
    const res = await fetch(`${API_URL}/categories?locale=${locale}`, { next: { revalidate: 300 } });
    if (!res.ok) return [];
    return res.json();
  } catch {
    return [];
  }
}

export async function generateMetadata({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<{ search?: string; category_id?: string }>;
}): Promise<Metadata> {
  const { locale } = await params;
  const { search } = await searchParams;
  const t = await getTranslations({ locale, namespace: "products" });

  const title = search ? `"${search}" – ${t("metaTitle")}` : t("metaTitle");

  return {
    title,
    description: t("metaDescription"),
    alternates: {
      canonical: `${SITE_URL}/${locale}/products`,
      languages: {
        en: `${SITE_URL}/en/products`,
        fr: `${SITE_URL}/fr/products`,
        ar: `${SITE_URL}/ar/products`,
      },
    },
    openGraph: {
      title,
      description: t("metaDescription"),
      url: `${SITE_URL}/${locale}/products`,
      siteName: "Martisana",
      type: "website",
      images: DEFAULT_OG_IMAGES,
    },
    robots: { index: !search, follow: true },
  };
}

/**
 * Desktop layout of the category photo tiles, so the last row is never left with a gap:
 * 1-3 categories share one row, 4 make a row of portrait tiles, 5 are 3 + 2, 6 are 3 + 3.
 * On a phone it is always two across (an odd last tile spans the full width).
 */
function tileLayout(n: number): { grid: string; tile: (i: number) => string } {
  if (n <= 1) return { grid: "md:grid-cols-1", tile: () => "md:aspect-[16/6]" };
  if (n === 2) return { grid: "md:grid-cols-2", tile: () => "md:aspect-[16/9]" };
  if (n === 3) return { grid: "md:grid-cols-3", tile: () => "md:aspect-[16/10]" };
  if (n === 4) return { grid: "md:grid-cols-4", tile: () => "md:aspect-[4/5]" };
  if (n === 5) return { grid: "md:grid-cols-6", tile: (i) => (i < 3 ? "md:col-span-2 md:aspect-[16/10]" : "md:col-span-3 md:aspect-[2/1]") };
  if (n % 3 === 0) return { grid: "md:grid-cols-3", tile: () => "md:aspect-[16/10]" };
  return { grid: "md:grid-cols-4", tile: () => "md:aspect-[4/5]" };
}

export default async function ProductsPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<{ category_id?: string; category?: string; search?: string; sort?: string; page?: string; min_price?: string; max_price?: string }>;
}) {
  const { locale } = await params;
  const { category_id, category, search, sort, page: pageParam, min_price, max_price } = await searchParams;
  const page = Math.max(1, Math.floor(Number(pageParam)) || 1);
  const t = await getTranslations({ locale, namespace: "products" });
  const tu = await getTranslations({ locale, namespace: "ui" });

  // Links like /products?category=pottery (homepage craft buttons) carry a slug.
  // Turn it into the id the filter works with, so the dropdown shows the selection too.
  if (category && !category_id) {
    const all = await fetchCategories(locale);
    const flat = all.flatMap((c) => [c, ...(c.children ?? [])]);
    const match = flat.find((c) => c.slug === category);
    redirect({
      href: { pathname: "/products", query: { ...(match ? { category_id: String(match.id) } : {}), ...(search ? { search } : {}) } },
      locale,
    });
  }

  // Plain /products (no filter, search, sort or page): a row per category instead of one long list.
  // Picking a category or any filter switches to the full grid below.
  const overview = !category_id && !search && !sort && !min_price && !max_price && page === 1;

  const [{ products, lastPage }, categories] = await Promise.all([
    overview ? Promise.resolve({ products: [] as Product[], lastPage: 1, total: 0 }) : fetchProducts({ category_id, search, sort, locale, page, min_price, max_price }),
    fetchCategories(locale),
  ]);

  const rows = overview
    ? (await Promise.all(categories.map(async (c) => ({ category: c, ...(await fetchProducts({ category_id: String(c.id), locale, perPage: 10 })) }))))
        .filter((r) => r.products.length > 0)
    : [];

  // Page links keep the current filters
  const pageHref = (n: number) => ({
    pathname: "/products",
    query: {
      ...(category_id ? { category_id } : {}),
      ...(search ? { search } : {}),
      ...(sort ? { sort } : {}),
      ...(min_price ? { min_price } : {}),
      ...(max_price ? { max_price } : {}),
      ...(n > 1 ? { page: String(n) } : {}),
    },
  });
  const pageLink = "px-4 py-2 min-h-[44px] flex items-center text-sm border border-stone/20 rounded-lg bg-white hover:bg-sand transition-colors";

  return (
    <div className="mx-auto max-w-6xl px-4 md:px-6 py-6 md:py-10">
      <h1 className="font-display text-3xl text-ink mb-8">{t("title")}</h1>

      {/* Filters are client-side but wrapped in Suspense for useSearchParams */}
      <Suspense>
        <ProductFilters categories={categories} />
      </Suspense>

      {overview && rows.length > 0 ? (
        <div className="space-y-6 md:space-y-8">
          {/* Category photo tiles: one tap to a craft */}
          <nav aria-label={t("categories")} className={`grid grid-cols-2 gap-2.5 md:gap-4 ${tileLayout(rows.length).grid}`}>
            {rows.map((r, i) => {
              const img = getImageUrl(r.category.icon_path);
              const tile = tileLayout(rows.length).tile(i);
              return (
                <Link key={r.category.id} href={{ pathname: "/products", query: { category_id: String(r.category.id) } }}
                  className={`group relative overflow-hidden rounded-2xl bg-[#3a3128] text-white aspect-square max-md:[&:last-child:nth-child(odd)]:col-span-2 max-md:[&:last-child:nth-child(odd)]:aspect-[16/8] ${tile} focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-deep`}>
                  {img && <Image src={img} alt="" fill sizes="(min-width: 768px) 380px, 50vw" className="object-cover transition-transform duration-500 group-hover:scale-105" />}
                  <span aria-hidden className="absolute inset-0 bg-gradient-to-t from-[#1f1b16]/85 via-[#1f1b16]/10 to-transparent" />
                  <span className="absolute inset-x-0 bottom-0 p-3.5 md:p-5">
                    <span className="block font-display text-2xl md:text-3xl leading-none">{r.category.localised_name ?? r.category.name}</span>
                    <span className="block mt-1.5 text-xs md:text-sm opacity-85">{t("piecesCount", { count: r.total })}</span>
                  </span>
                </Link>
              );
            })}
          </nav>

          {rows.map((r) => (
            <section key={r.category.id} aria-labelledby={`cat-${r.category.id}`} className="pt-4 md:pt-6">
              <div className="flex items-end justify-between gap-3 mb-3 md:mb-4">
                <h2 id={`cat-${r.category.id}`} className="font-display text-2xl md:text-3xl text-ink">
                  {t("popularIn", { name: r.category.localised_name ?? r.category.name })}
                </h2>
                <Link href={{ pathname: "/products", query: { category_id: String(r.category.id) } }}
                  className="shrink-0 min-h-[44px] flex items-center text-sm font-semibold text-gold-deep underline decoration-gold decoration-2 underline-offset-4">
                  {t("seeAllCount", { count: r.total })}
                </Link>
              </div>
              {/* Swipe on a phone, scroll on desktop */}
              <div className="-mx-4 px-4 md:mx-0 md:px-0 flex gap-3 md:gap-4 overflow-x-auto snap-x snap-mandatory scroll-px-4 md:scroll-px-0 pb-3">
                {r.products.map((p) => (
                  <div key={p.id} className="w-[46vw] max-w-[230px] sm:w-52 shrink-0 snap-start">
                    <ProductCard
              key={p.id}
              id={p.id}
              slug={p.slug}
              name={p.name}
              price={p.price}
              priceMax={p.price_max}
              soldPerMetre={p.sold_per_metre}
              priceIsFrom={p.price_is_from}
              rating={p.rating}
              storeName={p.seller?.store_name}
              storeSlug={p.seller?.store_slug}
              storeLogoPath={p.seller?.logo_path ?? undefined}
              categoryName={p.category?.localised_name ?? p.category?.name}
              imagePath={p.primary_image?.image_path}
              sellerId={p.seller?.id ?? 0}
              stockQuantity={p.stock_quantity ?? 0}
              isMadeToOrder={!!p.is_made_to_order}
            />
                  </div>
                ))}
              </div>
            </section>
          ))}

          <div className="text-center">
            <Link href={{ pathname: "/products", query: { sort: "popular" } }}
              className="inline-flex items-center px-6 py-3 min-h-[44px] text-sm font-semibold border border-stone/20 rounded-lg bg-white hover:bg-sand transition-colors">
              {t("allProducts")}
            </Link>
          </div>
        </div>
      ) : products.length === 0 ? (
        <EmptyState
          title={t("noProducts")}
          icon={
            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1">
              <circle cx="11" cy="11" r="8" />
              <path d="m21 21-4.35-4.35" />
            </svg>
          }
        />
      ) : (
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4 md:gap-6">
          {products.map((p) => (
            <ProductCard
              key={p.id}
              id={p.id}
              slug={p.slug}
              name={p.name}
              price={p.price}
              priceMax={p.price_max}
              soldPerMetre={p.sold_per_metre}
              priceIsFrom={p.price_is_from}
              rating={p.rating}
              storeName={p.seller?.store_name}
              storeSlug={p.seller?.store_slug}
              storeLogoPath={p.seller?.logo_path ?? undefined}
              categoryName={p.category?.localised_name ?? p.category?.name}
              imagePath={p.primary_image?.image_path}
              sellerId={p.seller?.id ?? 0}
              stockQuantity={p.stock_quantity ?? 0}
              isMadeToOrder={!!p.is_made_to_order}
            />
          ))}
        </div>
      )}

      {lastPage > 1 && (
        <nav aria-label="pagination" className="flex items-center justify-center gap-3 pt-8">
          {page > 1 && <Link href={pageHref(page - 1)} className={pageLink}>{tu("prev")}</Link>}
          <span className="text-sm text-stone" dir="ltr">{Math.min(page, lastPage)} / {lastPage}</span>
          {page < lastPage && <Link href={pageHref(page + 1)} className={pageLink}>{tu("next")}</Link>}
        </nav>
      )}
    </div>
  );
}
