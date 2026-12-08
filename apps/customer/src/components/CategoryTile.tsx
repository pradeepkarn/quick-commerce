import Ionicons from '@expo/vector-icons/Ionicons';
import { Image } from 'expo-image';
import { useState } from 'react';
import { Pressable, View } from 'react-native';

import { Text } from '@sprynt/ui';

import { useTheme } from '@/lib/theme';

const ICON_RULES: { match: RegExp; icon: keyof typeof Ionicons.glyphMap }[] = [
  { match: /fruit|veg|fresh|produce|farm/i, icon: 'leaf-outline' },
  { match: /dairy|milk|bread|egg|cheese|butter/i, icon: 'egg-outline' },
  { match: /snack|chip|biscuit|cookie|namkeen|sweet|choc/i, icon: 'fast-food-outline' },
  { match: /drink|juice|tea|coffee|soda|water|beverage/i, icon: 'cafe-outline' },
  { match: /atta|rice|dal|oil|grain|spice|masala|staple/i, icon: 'nutrition-outline' },
  { match: /meat|fish|chicken|seafood/i, icon: 'restaurant-outline' },
  { match: /clean|home|household|kitchen|paper|towel/i, icon: 'home-outline' },
  { match: /care|beauty|skin|hair|baby|health|pharma/i, icon: 'heart-outline' },
  { match: /toy|game|gift|fun|stationery/i, icon: 'gift-outline' },
  { match: /pet|dog|cat/i, icon: 'paw-outline' },
];

function pickCategoryIcon(name: string): keyof typeof Ionicons.glyphMap {
  for (const rule of ICON_RULES) {
    if (rule.match.test(name)) return rule.icon;
  }
  return 'grid-outline';
}

function isPlaceholderImage(url?: string | null): boolean {
  if (!url) return true;
  return url.includes('catalog-placeholder');
}

export interface CategoryTileProps {
  name: string;
  imageUrl?: string | null;
  onPress: () => void;
}

export function CategoryTile({ name, imageUrl, onPress }: CategoryTileProps) {
  const { colors } = useTheme();
  const [imgFailed, setImgFailed] = useState(false);
  const showFallback = imgFailed || isPlaceholderImage(imageUrl);

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={name}
      hitSlop={{ top: 4, bottom: 4, left: 2, right: 2 }}
      onPress={onPress}
      className="items-center p-[5px]"
      style={{ width: '25%' }}
    >
      <View className="aspect-square w-full items-center justify-center overflow-hidden rounded-lg border border-primary-100 bg-primary-50">
        {showFallback ? (
          <View className="items-center justify-center gap-1">
            <View className="h-10 w-10 items-center justify-center rounded-full bg-surface shadow-xs">
              <Ionicons name={pickCategoryIcon(name)} size={20} color={colors.primary.DEFAULT} />
            </View>
          </View>
        ) : (
          <Image
            source={{ uri: imageUrl! }}
            contentFit="cover"
            style={{ width: '100%', height: '100%' }}
            onError={() => setImgFailed(true)}
          />
        )}
      </View>
      <Text variant="tiny" tone="default" numberOfLines={2} className="mt-1.5 text-center leading-[14px]">
        {name}
      </Text>
    </Pressable>
  );
}
