import { router } from 'expo-router';
import { Linking } from 'react-native';

import type { Link } from '@sprynt/types';

/** Opens what a banner, tile or "See all" points at. */
export function openLink(link: Link): void {
  switch (link.type) {
    case 'category':
      router.push({ pathname: '/category/[id]', params: { id: link.categoryId, sub: link.subCategoryId ?? '' } });
      return;
    case 'product':
      router.push({ pathname: '/product/[id]', params: { id: link.productId } });
      return;
    case 'search':
      router.push({ pathname: '/search', params: { q: link.query } });
      return;
    case 'collection':
      router.push({ pathname: '/collection/[id]', params: { id: link.collectionId } });
      return;
    case 'url':
      void Linking.openURL(link.url);
      return;
  }
}
