import Ionicons from '@expo/vector-icons/Ionicons';
import { useLocalSearchParams } from 'expo-router';
import { useEffect, useState } from 'react';
import { Pressable, ScrollView, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import type { ProductSort } from '@sprynt/types';
import { Text } from '@sprynt/ui';

import { EmptyState } from '@/components/EmptyState';
import { FloatingCart } from '@/components/FloatingCart';
import { ProductGrid } from '@/components/Product';
import { BackButton } from '@/components/ScreenHeader';
import { SortChips } from '@/components/SortChips';
import { useSearch, useSuggest, useTrending } from '@/lib/queries';
import { useTheme } from '@/lib/theme';

function useDebounced<T>(value: T, ms: number): T {
  const [v, setV] = useState(value);
  useEffect(() => {
    const t = setTimeout(() => setV(value), ms);
    return () => clearTimeout(t);
  }, [value, ms]);
  return v;
}

/** Type → suggestions; submit or tap a suggestion → results. Empty box → trending searches. */
export default function SearchScreen() {
  const insets = useSafeAreaInsets();
  const { colors } = useTheme();
  const params = useLocalSearchParams<{ q?: string }>();
  const [text, setText] = useState(params.q ?? '');
  const [query, setQuery] = useState(params.q ?? '');
  const [sort, setSort] = useState<ProductSort>('relevance');
  const typed = useDebounced(text, 250);

  const trending = useTrending();
  const suggest = useSuggest(typed);
  const results = useSearch(query, sort);
  const list = results.data?.pages.flatMap((p) => p.data) ?? [];

  const submit = (q: string) => {
    setText(q);
    setQuery(q.trim());
  };
  const showingResults = query.length > 0 && query === text.trim();

  return (
    <View className="flex-1 bg-surface-sunken">
      <View className="flex-row items-center gap-1 border-b border-surface-line bg-surface px-2 pb-2" style={{ paddingTop: insets.top + 6 }}>
        <BackButton />
        <View className="h-11 flex-1 flex-row items-center gap-2 rounded-lg bg-surface-sunken px-3">
          <Ionicons name="search" size={18} color={colors.ink.muted} />
          <TextInput
            autoFocus
            value={text}
            onChangeText={setText}
            onSubmitEditing={() => submit(text)}
            returnKeyType="search"
            placeholder="Search milk, chips, atta…"
            placeholderTextColor={colors.ink.faint}
            accessibilityLabel="Search products"
            autoCorrect={false}
            className="flex-1 text-base text-ink"
          />
          {text.length > 0 && (
            <Pressable accessibilityRole="button" accessibilityLabel="Clear search" hitSlop={8} onPress={() => submit('')}>
              <Ionicons name="close-circle" size={18} color={colors.ink.faint} />
            </Pressable>
          )}
        </View>
      </View>

      {showingResults ? (
        <View className="flex-1">
          <SortChips value={sort} onChange={setSort} />
          <ProductGrid
            products={list}
            columns={2}
            loading={results.isPending}
            loadingMore={results.isFetchingNextPage}
            onEndReached={() => results.hasNextPage && results.fetchNextPage()}
            emptyNode={
              <EmptyState
                icon="search-outline"
                badgeIcon="sparkles-outline"
                title={`No matches for "${query}"`}
                message="Check the spelling or try a shorter word like milk, rice, or chips."
                actionLabel="Clear search"
                onAction={() => submit('')}
              />
            }
          />
        </View>
      ) : text.trim().length === 0 ? (
        <View className="gap-3 p-4">
          <Text variant="heading">Trending searches</Text>
          <View className="flex-row flex-wrap gap-2">
            {(trending.data?.terms ?? []).map((t) => (
              <Pressable key={t} accessibilityRole="button" onPress={() => submit(t)} className="min-h-[40px] flex-row items-center gap-1.5 rounded-full border border-surface-line bg-surface px-3.5 py-2">
                <Ionicons name="trending-up" size={14} color={colors.primary.DEFAULT} />
                <Text variant="label">{t}</Text>
              </Pressable>
            ))}
          </View>
        </View>
      ) : (
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ paddingBottom: 120 }}>
          {(suggest.data?.terms ?? []).map((t) => (
            <Pressable key={t} accessibilityRole="button" onPress={() => submit(t)} className="flex-row items-center gap-3 border-b border-surface-line bg-surface px-4 py-3 active:bg-surface-sunken">
              <Ionicons name="search" size={16} color={colors.ink.faint} />
              <Text className="flex-1">{t}</Text>
              <Ionicons name="arrow-up-outline" size={16} color={colors.ink.faint} style={{ transform: [{ rotate: '-45deg' }] }} />
            </Pressable>
          ))}
          {suggest.data && suggest.data.terms.length === 0 && (
            <Text tone="muted" className="p-4">
              No matches yet. Press search to look anyway.
            </Text>
          )}
        </ScrollView>
      )}
      <FloatingCart bottom={insets.bottom + 12} />
    </View>
  );
}
