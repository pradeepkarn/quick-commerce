import { ActivityIndicator, RefreshControl, ScrollView, View } from 'react-native';

import { Button, Text } from '@sprynt/ui';

import { FloatingCart } from '@/components/FloatingCart';
import { HomeSections } from '@/components/HomeSections';
import { ShopHeader } from '@/components/ShopHeader';
import { useHome } from '@/lib/queries';
import { useTheme } from '@/lib/theme';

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
          <ActivityIndicator className="py-16" color={colors.primary.DEFAULT} />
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
