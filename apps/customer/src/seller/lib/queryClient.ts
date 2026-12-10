import { QueryClient } from '@tanstack/react-query';

import { isSilentApiError } from '@sprynt/api';

export const sellerQueryClient = new QueryClient({
  defaultOptions: {
    queries: { retry: (count, error) => count < 1 && !isSilentApiError(error), staleTime: 30_000 },
  },
});
