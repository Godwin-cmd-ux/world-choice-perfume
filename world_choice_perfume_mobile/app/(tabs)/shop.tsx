import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { router, useLocalSearchParams } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  FlatList,
  Pressable,
  RefreshControl,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { CartButton } from '../../components/CartButton';
import { ScreenHeader } from '../../components/ScreenHeader';
import { UpdateGate } from '../../components/update/UpdateGate';
import { SwipeHoldScrollView } from '../../components/swipetabs';
import { EmptyView, ErrorView, LoadingView } from '../../components/ui';
import { errorMessage, fetchProducts, type ProductsPayload, type StockItem } from '../../lib/api';
import { useCart } from '../../lib/cart';
import { formatMoney } from '../../lib/format';
import { COLORS, RADIUS } from '../../lib/theme';

/**
 * SHOPPING — the mobile shop, wired to the same GET /api/products endpoint
 * the website shop uses (Customer\ProductController@index), so search,
 * category and brand filters behave exactly like the website. Availability is
 * company-wide; no branch picker decides where an order goes.
 */
const SEX_OPTIONS = [
  { value: 'all', label: 'All' },
  { value: 'male', label: "Men's" },
  { value: 'female', label: "Women's" },
  { value: 'unisex', label: 'Unisex' },
  { value: 'topwear', label: 'Topwear' },
  { value: 'accessories', label: 'Accessories' },
];

type Status = 'loading' | 'error' | 'ready';

function ChipRow({
  options,
  value,
  onChange,
}: {
  options: { value: string; label: string }[];
  value: string;
  onChange: (next: string) => void;
}) {
  return (
    /* SwipeHoldScrollView, not ScrollView: sliding the chips sideways must not
       move the tab bar. */
    <SwipeHoldScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chipRow}>
      {options.map((option) => {
        const active = option.value === value;
        return (
          <Pressable
            key={option.value}
            onPress={() => onChange(option.value)}
            style={[styles.chip, active && styles.chipActive]}
            accessibilityRole="button"
          >
            <Text style={[styles.chipText, active && styles.chipTextActive]} numberOfLines={1}>
              {option.label}
            </Text>
          </Pressable>
        );
      })}
    </SwipeHoldScrollView>
  );
}

function ProductCard({
  item,
  available,
  onPress,
}: {
  item: StockItem;
  available: boolean;
  onPress: () => void;
}) {
  // A stock row can arrive without its embedded product if the catalogue
  // changes mid-request; render a safe placeholder instead of throwing (a
  // throw here unmounts the whole screen, which on release Android closes the
  // app rather than showing a red box).
  const product = item.product ?? ({} as StockItem['product']);
  const image = (product.images ?? []).map((img) => img?.image_url).find(Boolean);

  return (
    <Pressable
      onPress={onPress}
      style={({ pressed }) => [styles.card, pressed && styles.pressed]}
      accessibilityRole="button"
      accessibilityLabel={product.name ?? 'Product'}
    >
      <View style={styles.cardImageWrap}>
        {image ? (
          <Image source={{ uri: image }} style={styles.cardImage} contentFit="cover" transition={200} />
        ) : (
          <View style={[styles.cardImage, styles.cardImageFallback]}>
            <Ionicons name="sparkles-outline" size={26} color={COLORS.textMuted} />
          </View>
        )}
        {available ? null : (
          <View style={styles.stockBadge}>
            <Text style={styles.stockBadgeText}>Out of Stock</Text>
          </View>
        )}
      </View>
      <View style={styles.cardBody}>
        <Text style={styles.cardName} numberOfLines={2}>
          {product.name ?? 'Unnamed product'}
        </Text>
        {product.brand ? (
          <Text style={styles.cardBrand} numberOfLines={1}>
            {product.brand}
          </Text>
        ) : null}
        <Text style={[styles.cardAvailability, available && styles.cardAvailable]}>
          {available ? 'Available' : 'Currently out of stock'}
        </Text>
      </View>
    </Pressable>
  );
}

export default function ShopScreen() {
  const params = useLocalSearchParams<{ sex_category?: string; brand?: string }>();
  // "Choose More Products" lands here — keep the basket in sight so the
  // customer can check out after browsing another perfume.
  const { count: cartCount, subtotal: cartSubtotal } = useCart();

  const [status, setStatus] = useState<Status>('loading');
  const [data, setData] = useState<ProductsPayload | null>(null);
  const [error, setError] = useState('');
  const [refreshing, setRefreshing] = useState(false);

  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [sex, setSex] = useState(() => params.sex_category ?? 'all');
  const [brand, setBrand] = useState(() => params.brand ?? 'all');

  // Debounce typing so the shared endpoint is not hit per keystroke.
  useEffect(() => {
    const timer = setTimeout(() => setDebouncedSearch(search.trim()), 400);
    return () => clearTimeout(timer);
  }, [search]);

  // Deep links (Home's category cards, brand cards, the brands page) land on
  // this tab with params. The tab stays mounted between visits, so the state
  // initializers above only run once — without these syncs a second visit
  // would keep the previous filter (e.g. "all genders") and silently ignore
  // the category the user just picked. Same for a brand opened from /brands.
  useEffect(() => {
    if (params.sex_category) setSex(params.sex_category);
  }, [params.sex_category]);

  useEffect(() => {
    if (params.brand) setBrand(params.brand);
  }, [params.brand]);

  const load = useCallback(
    async (mode: 'initial' | 'refresh' = 'initial') => {
      if (mode === 'refresh') setRefreshing(true);
      else setStatus('loading');
      try {
        const payload = await fetchProducts({
          search: debouncedSearch || undefined,
          sex_category: sex !== 'all' ? sex : undefined,
          brand: brand !== 'all' ? brand : undefined,
        });
        setData(payload);
        setStatus('ready');
      } catch (e) {
        setError(errorMessage(e));
        if (mode !== 'refresh') setStatus('error');
      } finally {
        setRefreshing(false);
      }
    },
    [debouncedSearch, sex, brand],
  );

  useEffect(() => {
    load();
  }, [load]);

  const brandOptions = [
    { value: 'all', label: 'All Brands' },
    ...(Array.isArray(data?.brands) ? data.brands : []).map((b) => ({ value: b, label: b })),
  ];
  if (brand !== 'all' && !brandOptions.some((o) => o.value === brand)) {
    brandOptions.splice(1, 0, { value: brand, label: brand });
  }

  const body = () => {
    if (status === 'loading') return <LoadingView label="Loading products…" />;
    if (status === 'error' || !data) return <ErrorView message={error} onRetry={() => load()} />;

    const items = (Array.isArray(data.products) ? data.products : []).filter(
      (item) => item && item.product_id != null,
    );
    const availableIds = new Set(
      (Array.isArray(data.available_product_ids) ? data.available_product_ids : []).map(Number),
    );

    if (items.length === 0) {
      return (
        <EmptyView
          title={
            debouncedSearch
              ? `No products match “${debouncedSearch}”`
              : 'No products are currently available'
          }
          hint={
            debouncedSearch || sex !== 'all' || brand !== 'all'
              ? 'Try a different search or clear some filters.'
              : 'Please check back soon.'
          }
        />
      );
    }

    // FlatList, not ScrollView: the catalogue is ~200 products with up to one
    // remote image each, and a ScrollView mounts every card and starts every
    // image download at once. On Android that memory spike gets the process
    // killed (the app closes as soon as the shop opens). Virtualising the grid
    // keeps only the visible cards and their images alive.
    return (
      <FlatList
        data={items}
        keyExtractor={(item, index) => `${String(item.product_id)}-${String(item.id ?? index)}`}
        numColumns={2}
        columnWrapperStyle={styles.gridRow}
        contentContainerStyle={styles.listContent}
        showsVerticalScrollIndicator={false}
        initialNumToRender={8}
        maxToRenderPerBatch={8}
        updateCellsBatchingPeriod={50}
        windowSize={5}
        removeClippedSubviews
        ListHeaderComponent={
          <Text style={styles.count}>
            <Text style={styles.countStrong}>{items.length}</Text>{' '}
            {items.length === 1 ? 'product' : 'products'}
          </Text>
        }
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => load('refresh')}
            tintColor={COLORS.gold}
            colors={[COLORS.gold]}
          />
        }
        renderItem={({ item }) => (
          <ProductCard
            item={item}
            available={availableIds.has(Number(item.product_id))}
            onPress={() =>
              router.push({
                pathname: '/product',
                params: { id: String(item.product_id) },
              })
            }
          />
        )}
      />
    );
  };

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <ScreenHeader title="Shopping" subtitle="World Choice Perfume" right={<CartButton />} />

      <View style={styles.filters}>
        <View style={styles.searchWrap}>
          <Ionicons name="search-outline" size={17} color={COLORS.textMuted} />
          <TextInput
            value={search}
            onChangeText={setSearch}
            placeholder="Search by name, brand, or category..."
            placeholderTextColor={COLORS.textMuted}
            style={styles.searchInput}
            autoCorrect={false}
            returnKeyType="search"
            accessibilityLabel="Search products"
          />
          {search ? (
            <Pressable onPress={() => setSearch('')} hitSlop={8} accessibility-label="Clear search">
              <Ionicons name="close-circle" size={17} color={COLORS.textMuted} />
            </Pressable>
          ) : null}
        </View>

        <ChipRow options={SEX_OPTIONS} value={sex} onChange={setSex} />
        <ChipRow options={brandOptions} value={brand} onChange={setBrand} />
      </View>

      {cartCount > 0 ? (
        <Pressable
          onPress={() => router.push('/cart')}
          style={({ pressed }) => [styles.cartStrip, pressed && styles.pressed]}
          accessibilityRole="button"
          accessibilityLabel={`Cart, ${cartCount} items, checkout`}
        >
          <Ionicons name="cart-outline" size={18} color={COLORS.goldBright} />
          <View style={styles.cartStripText}>
            <Text style={styles.cartStripTitle}>
              {cartCount} {cartCount === 1 ? 'item' : 'items'} · {formatMoney(cartSubtotal)}
            </Text>
            <Text style={styles.cartStripMeta} numberOfLines={1}>
              Ready to check out
            </Text>
          </View>
          <Text style={styles.cartStripCta}>Checkout</Text>
        </Pressable>
      ) : null}

      {body()}

      {/* Authorized update screen #2 — see lib/update/routes.ts. */}
      <UpdateGate />
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: {
    flex: 1,
    backgroundColor: COLORS.bg,
  },
  pressed: { opacity: 0.88 },

  filters: {
    paddingHorizontal: 16,
    paddingBottom: 10,
    gap: 8,
    borderBottomWidth: 1,
    borderBottomColor: COLORS.border,
  },
  searchWrap: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: COLORS.surface,
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: RADIUS.md,
    paddingHorizontal: 12,
    height: 44,
  },
  searchInput: {
    flex: 1,
    color: COLORS.text,
    fontSize: 14,
    paddingVertical: 0,
  },
  chipRow: {
    gap: 8,
    paddingRight: 16,
  },
  chip: {
    paddingHorizontal: 14,
    paddingVertical: 8,
    borderRadius: RADIUS.pill,
    backgroundColor: COLORS.surface,
    borderWidth: 1,
    borderColor: COLORS.border,
    maxWidth: 190,
  },
  chipActive: {
    backgroundColor: COLORS.goldSoft,
    borderColor: COLORS.goldBorder,
  },
  chipText: {
    color: COLORS.textSecondary,
    fontSize: 12.5,
    fontWeight: '600',
  },
  chipTextActive: {
    color: COLORS.goldBright,
  },

  listContent: {
    paddingHorizontal: 16,
    paddingTop: 12,
    paddingBottom: 40,
  },
  cartStrip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    marginHorizontal: 16,
    marginTop: 12,
    paddingHorizontal: 14,
    paddingVertical: 10,
    borderRadius: RADIUS.md,
    backgroundColor: COLORS.goldSoft,
    borderWidth: 1,
    borderColor: COLORS.goldBorder,
  },
  cartStripText: { flex: 1, gap: 2 },
  cartStripTitle: {
    color: COLORS.goldBright,
    fontSize: 13.5,
    fontWeight: '700',
  },
  cartStripMeta: {
    color: COLORS.textSecondary,
    fontSize: 11.5,
  },
  cartStripCta: {
    color: COLORS.goldBright,
    fontSize: 13,
    fontWeight: '800',
  },

  count: {
    color: COLORS.textMuted,
    fontSize: 12.5,
    marginBottom: 10,
  },
  countStrong: {
    color: COLORS.textSecondary,
    fontWeight: '700',
  },
  gridRow: {
    gap: 12,
  },
  card: {
    flex: 1,
    maxWidth: '48.5%',
    backgroundColor: COLORS.surface,
    borderRadius: RADIUS.lg,
    borderWidth: 1,
    borderColor: COLORS.border,
    overflow: 'hidden',
  },
  cardImageWrap: {
    width: '100%',
    height: 150,
    backgroundColor: COLORS.surfaceHigh,
  },
  cardImage: {
    width: '100%',
    height: '100%',
  },
  cardImageFallback: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  stockBadge: {
    position: 'absolute',
    top: 8,
    left: 8,
    backgroundColor: 'rgba(17, 17, 17, 0.85)',
    borderWidth: 1,
    borderColor: COLORS.dangerBorder,
    borderRadius: RADIUS.pill,
    paddingHorizontal: 8,
    paddingVertical: 3,
  },
  stockBadgeText: {
    color: COLORS.danger,
    fontSize: 10,
    fontWeight: '700',
  },
  cardBody: {
    padding: 10,
    gap: 3,
  },
  cardName: {
    color: COLORS.text,
    fontSize: 13.5,
    fontWeight: '700',
    lineHeight: 18,
  },
  cardBrand: {
    color: COLORS.textMuted,
    fontSize: 11.5,
  },
  cardAvailability: {
    color: COLORS.textMuted,
    fontSize: 11.5,
    fontWeight: '600',
    marginTop: 2,
  },
  cardAvailable: {
    color: COLORS.gold,
  },
});
