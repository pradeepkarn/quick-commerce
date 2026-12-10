import { RefreshControl, ScrollView, View } from 'react-native';

import { Button, Skeleton, Text } from '@sprynt/ui';

import { FloatingCart } from '@/components/FloatingCart';
import { HomeSections } from '@/components/HomeSections';
import { ShopHeader } from '@/components/ShopHeader';
import { useHome } from '@/lib/queries';
import { useTheme } from '@/lib/theme';

function HomeSkeleton() {
  return (
    <View className="gap-6 py-4">
      <View className="px-4">
        <Skeleton className="w-full rounded-lg" style={{ aspectRatio: 20 / 9 }} />
      </View>
      <View className="gap-3 px-4">
        <Skeleton height={20} width={140} />
        <View className="flex-row flex-wrap" style={{ marginHorizontal: -5 }}>
          {[0, 1, 2, 3, 4, 5, 6, 7].map((i) => (
            <View key={i} className="items-center p-[5px]" style={{ width: '25%' }}>
              <Skeleton className="aspect-square w-full rounded-lg" />
              <Skeleton height={10} width="70%" className="mt-1.5" />
            </View>
          ))}
        </View>
      </View>
      {[0, 1].map((rail) => (
        <View key={rail} className="gap-3">
          <View className="flex-row items-center justify-between px-4">
            <Skeleton height={20} width={120} />
            <Skeleton height={14} width={52} />
          </View>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 16, gap: 10 }}>
            {[0, 1, 2].map((card) => (
              <View key={card} style={{ width: 132 }} className="gap-2 rounded-lg border border-surface-line bg-surface p-2.5">
                <Skeleton className="aspect-square w-full rounded" />
                <Skeleton height={12} width="85%" />
                <Skeleton height={10} width="50%" />
                <Skeleton height={34} width="100%" className="mt-1" />
              </View>
            ))}
          </ScrollView>
        </View>
      ))}
    </View>
  );
}

export default function Home() {
  const home = useHome();
  const { colors } = useTheme();

  return (
    <View className="flex-1 bg-surface-sunken">
      <ShopHeader />
      <ScrollView
        contentContainerStyle={{ paddingBottom: 96 }}
        refreshControl={<RefreshControl refreshing={home.isRefetching} onRefresh={() => void home.refetch()} tintColor={colors.primary.DEFAULT} />}
      >
        {home.isPending ? (
          <HomeSkeleton />
        ) : home.isError ? (
          <View className="items-center gap-3 px-8 py-16">
            <Text className="text-center">Couldn’t load the shop. Check your internet and try again.</Text>
            <Button title="Try again" look="outline" onPress={() => home.refetch()} />
          </View>
        ) : (
          <HomeSections sections={home.data.sections} />
        )}
      </ScrollView>
      <FloatingCart />
    </View>
  );
}
