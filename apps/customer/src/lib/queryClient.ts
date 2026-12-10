import { QueryClient } from '@tanstack/react-query';

import { isApiError, isSilentApiError } from '@sprynt/api';

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 60_000,
      // Don't retry answers the server meant (404, 422 …); retry network trouble twice
      retry: (count, e) => count < 2 && !isSilentApiError(e) && !(isApiError(e) && e.status >= 400 && e.status < 500),
    },
  },
});
