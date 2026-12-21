import { computed, onBeforeUnmount, ref, watch, type Ref } from 'vue';
import {
  fetchPublicActiveScreenDesign,
  type ActivePublicScreenDesign,
} from '../api/client';

const STYLE_ELEMENT_ID = 'wr-active-screen-design-css';

const designCache = new Map<string, ActivePublicScreenDesign | null>();

export function invalidateScreenDesignCache(screenKey?: string): void {
  if (screenKey) {
    designCache.delete(screenKey);
  } else {
    designCache.clear();
  }
}

function isSafeCssValue(val: string): boolean {
  const trimmed = val.trim();
  if (trimmed.length === 0 || trimmed.length > 120) return false;
  if (/[;{}<>]|url\s*\(|expression\s*\(|@import|javascript:/i.test(trimmed)) {
    return false;
  }
  return true;
}

function buildCssFromJsonDesign(rawJson: string): string {
  try {
    const parsed = JSON.parse(rawJson) as Record<string, unknown>;
    if (!parsed || typeof parsed !== 'object') return '';

    const tokenSource =
      parsed.tokens && typeof parsed.tokens === 'object' && !Array.isArray(parsed.tokens)
        ? (parsed.tokens as Record<string, unknown>)
        : parsed;

    const declarations: string[] = [];
    for (const [rawKey, rawVal] of Object.entries(tokenSource)) {
      if (typeof rawVal !== 'string' && typeof rawVal !== 'number') continue;
      const valStr = String(rawVal);
      if (!isSafeCssValue(valStr)) continue;

      const cleanKey = rawKey.trim().replace(/[^a-zA-Z0-9_-]/g, '');
      if (!cleanKey) continue;
      const cssVar = cleanKey.startsWith('--') ? cleanKey : `--wr-${cleanKey}`;
      declarations.push(`  ${cssVar}: ${valStr.trim()};`);
    }

    const parts: string[] = [];
    if (declarations.length > 0) {
      parts.push(`:root {\n${declarations.join('\n')}\n}`);
    }
    if (typeof parsed.custom_css === 'string' && parsed.custom_css.trim().length > 0) {
      parts.push(parsed.custom_css);
    }
    return parts.join('\n');
  } catch {
    return '';
  }
}

function applyScopedStylesheet(cssText: string): void {
  if (typeof document === 'undefined') return;
  const existing = document.getElementById(STYLE_ELEMENT_ID);
  if (!cssText.trim()) {
    existing?.remove();
    return;
  }
  const styleEl = existing ?? document.createElement('style');
  styleEl.id = STYLE_ELEMENT_ID;
  styleEl.textContent = cssText;
  if (!existing) {
    document.head.appendChild(styleEl);
  }
}

export function useActiveScreenDesign(screenKey: Ref<string | null>) {
  const activeDesign = ref<ActivePublicScreenDesign | null>(null);
  let requestSeq = 0;

  async function syncDesign(key: string | null): Promise<void> {
    const seq = ++requestSeq;

    if (!key) {
      activeDesign.value = null;
      applyScopedStylesheet('');
      return;
    }

    if (designCache.has(key)) {
      const cached = designCache.get(key) ?? null;
      if (seq !== requestSeq) return;
      activeDesign.value = cached;
      applyActiveDesignStyles(cached);
      return;
    }

    try {
      const fetched = await fetchPublicActiveScreenDesign(key);
      if (seq !== requestSeq) return;
      designCache.set(key, fetched);
      activeDesign.value = fetched;
      applyActiveDesignStyles(fetched);
    } catch {
      if (seq !== requestSeq) return;
      activeDesign.value = null;
      applyScopedStylesheet('');
    }
  }

  function applyActiveDesignStyles(design: ActivePublicScreenDesign | null): void {
    if (!design) {
      applyScopedStylesheet('');
      return;
    }
    if (design.file_type === 'css') {
      applyScopedStylesheet(design.content_body);
      return;
    }
    if (design.file_type === 'json') {
      applyScopedStylesheet(buildCssFromJsonDesign(design.content_body));
      return;
    }
    applyScopedStylesheet('');
  }

  watch(
    screenKey,
    (nextKey) => {
      void syncDesign(nextKey);
    },
    { immediate: true },
  );

  onBeforeUnmount(() => {
    applyScopedStylesheet('');
  });

  const customHtmlBody = computed<string | null>(() => {
    if (!activeDesign.value || activeDesign.value.file_type !== 'html') {
      return null;
    }
    return activeDesign.value.content_body;
  });

  const isFullPageLandingHtml = computed<boolean>(
    () => screenKey.value === 'landing_website' && customHtmlBody.value !== null,
  );

  return {
    activeDesign,
    customHtmlBody,
    isFullPageLandingHtml,
  };
}
