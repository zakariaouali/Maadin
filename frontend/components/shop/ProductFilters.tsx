"use client";

import { useRouter, usePathname } from "@/i18n/navigation";
import { useSearchParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { useCallback } from "react";

interface Category {
  id: number;
  name: string;
  localised_name: string;
  children?: Category[];
}

interface ProductFiltersProps {
  categories: Category[];
}

export function ProductFilters({ categories }: ProductFiltersProps) {
  const t = useTranslations("products");
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const currentCategory = searchParams.get("category_id") ?? "";
  const currentSort = searchParams.get("sort") ?? "popular";
  const currentSearch = searchParams.get("search") ?? "";

  const minPrice = searchParams.get("min_price") ?? "";
  const maxPrice = searchParams.get("max_price") ?? "";

  // Both ends are optional; an empty box removes that limit
  const handlePrice = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const data = new FormData(e.currentTarget);
    const params = new URLSearchParams(searchParams.toString());
    params.delete("page");
    let low = String(data.get("min_price") ?? "");
    let high = String(data.get("max_price") ?? "");
    if (low && high && Number(low) > Number(high)) [low, high] = [high, low];
    if (low) params.set("min_price", low); else params.delete("min_price");
    if (high) params.set("max_price", high); else params.delete("max_price");
    router.push(`${pathname}?${params.toString()}`);
  };

  const updateParam = useCallback(
    (key: string, value: string) => {
      const params = new URLSearchParams(searchParams.toString());
      if (value) {
        params.set(key, value);
      } else {
        params.delete(key);
      }
      params.delete("page"); // a new filter starts again at the first page
      router.push(`${pathname}?${params.toString()}`);
    },
    [router, pathname, searchParams]
  );

  const handleSearch = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const form = e.currentTarget;
    const value = (form.elements.namedItem("search") as HTMLInputElement).value;
    updateParam("search", value);
  };

  return (
    <div className="mb-8 space-y-3">
    <div className="flex flex-col sm:flex-row gap-3">
      {/* Search */}
      <form onSubmit={handleSearch} className="flex gap-2 flex-1">
        <input
          name="search"
          defaultValue={currentSearch}
          placeholder={t("searchPlaceholder")}
          className="flex-1 border border-stone/30 rounded-sm px-3 py-2 text-sm outline-none focus:border-gold-deep"
        />
        <button
          type="submit"
          className="bg-gold hover:bg-gold-deep text-ink px-4 py-2 rounded-sm text-sm transition-colors"
        >
          {t("filterBy")}
        </button>
      </form>

      {/* Category */}
      <select
        value={currentCategory}
        onChange={(e) => updateParam("category_id", e.target.value)}
        className="border border-stone/30 rounded-sm px-3 py-2 text-sm outline-none focus:border-gold-deep bg-white min-w-[160px]"
      >
        <option value="">{t("allCategories")}</option>
        {categories.map((c) =>
          c.children && c.children.length > 0 ? (
            // A craft with sub-categories: choosing the craft itself shows all of them
            <optgroup key={c.id} label={c.localised_name}>
              <option value={c.id}>{c.localised_name}</option>
              {c.children.map((child) => (
                <option key={child.id} value={child.id}>
                  {"  "}{child.localised_name}
                </option>
              ))}
            </optgroup>
          ) : (
            <option key={c.id} value={c.id}>
              {c.localised_name}
            </option>
          )
        )}
      </select>

      {/* Sort */}
      <select
        value={currentSort}
        onChange={(e) => updateParam("sort", e.target.value)}
        className="border border-stone/30 rounded-sm px-3 py-2 text-sm outline-none focus:border-gold-deep bg-white min-w-[160px]"
      >
        <option value="popular">{t("sortPopular")}</option>
        <option value="newest">{t("sortNewest")}</option>
        <option value="price_low">{t("sortPriceLow")}</option>
        <option value="price_high">{t("sortPriceHigh")}</option>
        <option value="rating">{t("sortRating")}</option>
      </select>
    </div>

      {/* Price range: the key refills the boxes when the address changes */}
      <form key={`${minPrice}-${maxPrice}`} onSubmit={handlePrice} className="flex flex-wrap items-center gap-2">
        <span className="text-sm text-stone">{t("priceFilter")}</span>
        <input name="min_price" type="number" min="0" step="any" defaultValue={minPrice} placeholder={t("priceFrom")} aria-label={t("priceFrom")}
          className="w-28 border border-stone/30 rounded-sm px-3 py-2 text-sm outline-none focus:border-gold-deep" />
        <span className="text-stone">–</span>
        <input name="max_price" type="number" min="0" step="any" defaultValue={maxPrice} placeholder={t("priceUpTo")} aria-label={t("priceUpTo")}
          className="w-28 border border-stone/30 rounded-sm px-3 py-2 text-sm outline-none focus:border-gold-deep" />
        <button type="submit" className="border border-stone/30 bg-white hover:bg-sand px-4 py-2 rounded-sm text-sm transition-colors">{t("filterBy")}</button>
        {(minPrice || maxPrice) && (
          <button type="button" className="text-sm text-gold-deep hover:underline"
            onClick={() => { const p = new URLSearchParams(searchParams.toString()); ["min_price", "max_price", "page"].forEach((k) => p.delete(k)); router.push(`${pathname}?${p.toString()}`); }}>
            {t("priceClear")}
          </button>
        )}
      </form>
    </div>
  );
}
