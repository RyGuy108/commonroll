import { useCallback, useEffect, useState } from 'react';

import { loadOperationsFeed } from './api';
import { previewFeed } from './preview-feed';
import type { OperationsFeedResult } from './types';

const initialResult: OperationsFeedResult = {
  feed: previewFeed,
  source: 'preview',
  message: 'Loading current temple information…',
};

export function useOperationsFeed() {
  const [result, setResult] = useState<OperationsFeedResult>(initialResult);
  const [isLoading, setIsLoading] = useState(true);

  const refresh = useCallback(async (signal?: AbortSignal) => {
    setIsLoading(true);
    try {
      setResult(await loadOperationsFeed(signal));
    } finally {
      if (!signal?.aborted) {
        setIsLoading(false);
      }
    }
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    let active = true;
    void loadOperationsFeed(controller.signal)
      .then((nextResult) => {
        if (active) {
          setResult(nextResult);
        }
      })
      .finally(() => {
        if (active) {
          setIsLoading(false);
        }
      });
    return () => {
      active = false;
      controller.abort();
    };
  }, []);

  return { ...result, isLoading, refresh: () => refresh() };
}
