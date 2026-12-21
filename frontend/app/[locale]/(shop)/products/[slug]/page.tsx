import { jsonLdString } from "@/lib/jsonld";
import { cache, Suspense } from "react";
import { notFound } from "next/navigation";
import { getTranslations } from "next-intl/server";
import Image from "next/image";
import { Link } from "@/i18n/navigation";
import { Badge } from "@/components/ui";
import { ProductActions } from "@/components/shop/ProductActions";
import { ProductImageGallery } from "@/components/shop/ProductImageGallery";
import { getImageUrl } from "@/lib/image";
import { ProductReviews, ReviewsSkeleton } from "./ProductReviews";
import type { Metadata } from "next";
import { formatPriceRange, formatPrice } from "@/lib/i18n-helpers";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api";
const SITE_URL = process.env.NEXT_PUBLIC_SITE_URL ?? "http://localhost:3000";

interface ProductImage {
  id: number;
  image_path: string;
  is_primary: boolean;
}

interface ProductDetail {
  id: number;
  name: string;
  slug: string;
  description: string;
  short_description?: string;
  price: string;
  price_max?: string | null;
  stock_quantity: number;
  is_made_to_order?: boolean;
  sold_per_metre?: boolean;
  price_is_from?: boolean;
  rating: string;
  total_reviews: number;
  images: ProductImage[];
  category?: { name: string; name_fr?: string; name_ar?: string; localised_name?: string; slug: string };
  seller?: {
    id: number;
    user_id: number;
    store_name: string;
    store_slug: string;
    rating: string;
    level: string;
  };
}

const getProduct = cache(async (slug: string, locale: string): Promise<ProductDetail | null> => {
  try {
    const res = await fetch(`${API_URL}/products/${slug}?locale=${locale}`, { next: { revalidate: 60 } });
    if (!res.ok) return null;
    return res.json();
  } catch {
    return null;
  }
});


export async function generateMetadata({
  params,
}: {
  params: Promise<{ locale: string; slug: string }>;
}): Promise<Metadata> {
  const { locale, slug } = await params;
  const product = await getProduct(slug, locale);
  if (!product) {
    const tu = await getTranslations({ locale, namespace: "ui" });
    return { title: tu("productNotFound") };
  }

  const description = (product.short_description || product.description || "")
    .replace(/<[^>]+>/g, "")
    .slice(0, 160);

  const primaryImage = product.images.find((i) => i.is_primary) ?? product.images[0];
  const ogImage = primaryImage ? getImageUrl(primaryImage.image_path)! : undefined;

  return {
    title: `${product.name} | Martisana`,
    description,
    alternates: {
      canonical: `${SITE_URL}/${locale}/products/${slug}`,
      languages: {
        en: `${SITE_URL}/en/products/${slug}`,
        fr: `${SITE_URL}/fr/products/${slug}`,
        ar: `${SITE_URL}/ar/products/${slug}`,
      },
    },
    openGraph: {
      title: product.name,
      description,
      url: `${SITE_URL}/${locale}/products/${slug}`,
      siteName: "Martisana",
      type: "website",
      images: ogImage ? [{ url: ogImage, alt: product.name }] : [],
    },
    twitter: {
      card: "summary_large_image",
      title: product.name,
      description,
      images: ogImage ? [ogImage] : [],
    },
  };
}

export default async function ProductDetailPage({
  params,
}: {
  params: Promise<{ locale: string; slug: string }>;
}) {
  const { locale, slug } = await params;
  const product = await getProduct(slug, locale);
  if (!product) notFound();

  const t = await getTranslations({ locale, namespace: "products" });
  const tu = await getTranslations({ locale, namespace: "ui" });

  const primaryImage = product.images.find((i) => i.is_primary) ?? product.images[0];

  const madeToOrder = !!product.is_made_to_order;
  const inStock = madeToOrder || product.stock_quantity > 0;

  // JSON-LD: Product structured data
  const jsonLd = {
    "@context": "https://schema.org",
    "@type": "Product",
    name: product.name,
    description: product.description,
    image: product.images.map((img) => getImageUrl(img.image_path)!),
    sku: product.slug,
    brand: product.seller
      ? { "@type": "Brand", name: product.seller.store_name }
      : undefined,
    offers: {
      ...(product.price_is_from
        ? { "@type": "AggregateOffer", lowPrice: product.price }
        : product.price_max
        ? { "@type": "AggregateOffer", lowPrice: product.price, highPrice: product.price_max }
        : { "@type": "Offer", price: product.price }),
      priceCurrency: "MAD",
      availability: madeToOrder
        ? "https://schema.org/MadeToOrder"
        : inStock
          ? "https://schema.org/InStock"
          : "https://schema.org/OutOfStock",
      seller: product.seller
        ? { "@type": "Organization", name: product.seller.store_name }
        : undefined,
    },
    ...(product.total_reviews > 0 && {
      aggregateRating: {
        "@type": "AggregateRating",
        ratingValue: product.rating,
        reviewCount: product.total_reviews,
        bestRating: 5,
        worstRating: 1,
      },
    }),
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: jsonLdString(jsonLd) }}
      />

      <div className="mx-auto max-w-6xl px-4 md:px-6 py-6 md:py-10">
        {/* Breadcrumb */}
        <nav className="text-xs text-stone mb-8 flex items-center gap-2">
          <Link href="/" className="hover:text-ink transition-colors">{tu("home")}</Link>
          <span>/</span>
          <Link href="/products" className="hover:text-ink transition-colors">{t("title")}</Link>
          {product.category && (
            <>
              <span>/</span>
              <Link
                href={`/products?category_id=${product.category.slug}`}
                className="hover:text-ink transition-colors"
              >
                {product.category.localised_name ?? product.category.name}
              </Link>
            </>
          )}
          <span>/</span>
          <span className="text-ink line-clamp-1">{product.name}</span>
        </nav>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-6 md:gap-10 lg:gap-16">
          {/* Images */}
          <ProductImageGallery images={product.images} productName={product.name} />

          {/* Info */}
          <div className="flex flex-col gap-5">
            {/* Category */}
            {product.category && (
              <Link
                href={`/products?category_id=${product.category.slug}`}
                className="text-xs text-stone uppercase tracking-widest hover:text-gold-deep transition-colors"
              >
                {product.category.localised_name ?? product.category.name}
              </Link>
            )}

            <h1 className="font-display text-3xl md:text-4xl text-ink leading-tight">
              {product.name}
            </h1>

            {/* Rating */}
            {product.total_reviews > 0 && (
              <div className="flex items-center gap-2">
                <div className="flex">
                  {[1, 2, 3, 4, 5].map((star) => (
                    <svg
                      key={star}
                      width="16"
                      height="16"
                      viewBox="0 0 24 24"
                      fill={star <= Math.round(Number(product.rating)) ? "#c9a227" : "none"}
                      stroke="#c9a227"
                      strokeWidth="1.5"
                    >
                      <path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" />
                    </svg>
                  ))}
                </div>
                <span className="text-sm text-stone">
                  {product.rating} ({product.total_reviews} {t("reviews")})
                </span>
              </div>
            )}

            {/* Price */}
            <p className="text-3xl font-semibold text-ink">{formatPriceRange(product.price, product.price_max, locale, !!product.sold_per_metre, !!product.price_is_from)}</p>

            {/* Stock */}
            <div className="flex items-center gap-2">
              <Badge variant={madeToOrder ? "info" : inStock ? "success" : "danger"}>
                {madeToOrder ? tu("madeToOrder") : inStock ? `${product.stock_quantity} ${t("stock")}` : t("outOfStock")}
              </Badge>
              {madeToOrder && <span className="text-xs text-stone">{tu("madeToOrderHint")}</span>}
            </div>

            {/* Description */}
            {product.description && (
              <p className="text-sm text-stone leading-relaxed">{product.description}</p>
            )}

            <div className="zellige-divider" />

            {/* Seller */}
            {product.seller && (
              <div className="flex items-center justify-between text-sm">
                <span className="text-stone">
                  {t("soldBy")}{" "}
                  <Link
                    href={`/stores/${product.seller.store_slug}`}
                    className="text-ink font-medium hover:text-gold-deep transition-colors"
                  >
                    {product.seller.store_name}
                  </Link>
                </span>
                <Link
                  href={`/stores/${product.seller.store_slug}`}
                  className="text-xs text-gold-deep hover:underline"
                >
                  {t("viewStore")} →
                </Link>
              </div>
            )}

            {/* Actions (client component) */}
            <ProductActions
              product={{
                id: product.id,
                name: product.name,
                slug: product.slug,
                price: product.price,
                price_max: product.price_max,
                stock_quantity: product.stock_quantity,
                is_made_to_order: madeToOrder,
                sold_per_metre: product.sold_per_metre,
                price_is_from: product.price_is_from,
                seller: product.seller,
                primaryImagePath: primaryImage?.image_path,
              }}
              initialInWishlist={false}
            />
          </div>
        </div>

        {/* Reviews — streamed separately so product renders first */}
        <Suspense fallback={<ReviewsSkeleton />}>
          <ProductReviews productId={product.id} totalReviews={product.total_reviews} locale={locale} />
        </Suspense>
      </div>
    </>
  );
}
