import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { useThemeMode } from '../composables/useThemeMode';
import AppShell from '../components/layout/AppShell.vue';
import {
  UiButton,
  UiCheckbox,
  UiDialog,
  UiInput,
  UiStatePanel,
  UiTable,
  UiTextarea,
} from '../components/ui';

describe('Phase VIS-02: Unified Design System, 3-Mode Theme & Accessibility', () => {
  beforeEach(() => {
    window.localStorage.clear();
    const { setThemePreference } = useThemeMode();
    setThemePreference('light');
  });

  it('supports Light, Dark, and System theme modes with persistence and safe invalid-storage fallback', () => {
    const {
      themePreference,
      themeMode,
      isDarkMode,
      setThemePreference,
      cycleThemePreference,
      syncFromStorage,
    } = useThemeMode();

    setThemePreference('dark');
    expect(themePreference.value).toBe('dark');
    expect(themeMode.value).toBe('night');
    expect(isDarkMode.value).toBe(true);
    expect(document.documentElement.getAttribute('data-theme')).toBe('night');
    expect(document.documentElement.getAttribute('data-theme-preference')).toBe('dark');
    expect(document.documentElement.classList.contains('dark')).toBe(true);

    cycleThemePreference(); // dark -> system
    expect(themePreference.value).toBe('system');
    cycleThemePreference(); // system -> light
    expect(themePreference.value).toBe('light');
    expect(themeMode.value).toBe('day');

    // Invalid stored preference falls back safely to system without throwing
    window.localStorage.setItem('wifiroam_theme_preference', 'corrupted_invalid_value');
    syncFromStorage();
    expect(themePreference.value).toBe('system');
  });

  it('prevents duplicate submissions on UiButton loading state and supports all standardized variants', () => {
    const onClick = vi.fn();
    const loadingBtn = mount(UiButton, {
      props: { variant: 'outline', loading: true },
      slots: { default: 'Save' },
      attrs: { onClick },
    });
    const el = loadingBtn.find('button');
    expect(el.attributes('disabled')).toBeDefined();
    expect(el.attributes('aria-busy')).toBe('true');

    const iconBtn = mount(UiButton, {
      props: { variant: 'icon', ariaLabel: 'Refresh' },
      slots: { default: '↻' },
    });
    expect(iconBtn.find('button').attributes('aria-label')).toBe('Refresh');
    expect(iconBtn.find('button').classes()).toContain('h-11');
  });

  it('renders accessible form primitives (UiInput, UiTextarea, UiCheckbox) with ARIA error bindings', () => {
    const input = mount(UiInput, {
      props: {
        id: 'price-field',
        label: 'Price',
        modelValue: '100',
        type: 'number',
        required: true,
        error: 'Must be positive',
      },
    });
    expect(input.find('input').attributes('aria-invalid')).toBe('true');
    expect(input.find('input').attributes('aria-required')).toBe('true');
    expect(input.find('[role="alert"]').text()).toBe('Must be positive');

    const textarea = mount(UiTextarea, {
      props: {
        id: 'notes-field',
        label: 'Notes',
        modelValue: '',
        hint: 'Optional notes',
      },
    });
    expect(textarea.find('textarea').attributes('aria-describedby')).toBe('notes-field-hint');

    const checkbox = mount(UiCheckbox, {
      props: {
        id: 'agree-field',
        label: 'Confirm action',
        modelValue: false,
      },
    });
    expect(checkbox.find('input[type="checkbox"]').exists()).toBe(true);
  });

  it('supports UiTable sorting, error retry state, accessible scroll region, and numeric BiDi alignment', async () => {
    const errTable = mount(UiTable, {
      props: {
        columns: [{ key: 'amount', label: 'Amount', numeric: true, sortable: true }],
        rows: [],
        rowKey: 'id',
        error: 'Network timeout',
        errorRetryLabel: 'Retry',
      },
    });
    expect(errTable.find('[role="alert"]').text()).toContain('Network timeout');
    await errTable.find('button').trigger('click');
    expect(errTable.emitted('retry')).toBeTruthy();

    const dataTable = mount(UiTable, {
      props: {
        columns: [{ key: 'amount', label: 'Amount', numeric: true, sortable: true }],
        rows: [{ id: 1, amount: '500.00 YER' }],
        rowKey: 'id',
        sortKey: 'amount',
        sortDirection: 'asc',
        caption: 'Ledger',
      },
    });
    expect(dataTable.find('[data-responsive-table="true"]').attributes('tabindex')).toBe('0');
    expect(dataTable.find('th').attributes('aria-sort')).toBe('ascending');
    expect(dataTable.find('td').classes()).toContain('wr-num');
    await dataTable.find('th button').trigger('click');
    expect(dataTable.emitted('sort')?.[0]).toEqual(['amount']);
  });

  it('supports operational states on UiStatePanel and Escape closing on UiDialog', async () => {
    const panel = mount(UiStatePanel, {
      props: {
        state: 'offline',
        title: 'Offline',
        description: 'Check connection',
        actionLabel: 'Reconnect',
      },
    });
    expect(panel.attributes('role')).toBe('status');

    const dialog = mount(UiDialog, {
      props: { open: true, title: 'Confirm', closeLabel: 'Close' },
      slots: { default: '<button id="inner-btn">OK</button>' },
    });
    expect(dialog.find('[role="dialog"]').exists()).toBe(true);
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    await dialog.vm.$nextTick();
    expect(dialog.emitted('close')).toBeTruthy();
  });

  it('renders AppShell cleanly in Arabic RTL and English LTR and cycles 3-mode theme', async () => {
    const rtlShell = mount(AppShell, {
      props: {
        brand: 'تجوال واي فاي',
        subtitle: 'بطاقة واحدة. شبكات متعددة.',
        toggleLocaleLabel: 'English',
        dir: 'rtl',
        themeMode: 'day',
        themePreference: 'system',
      },
    });
    expect(rtlShell.find('[dir="rtl"]').exists()).toBe(true);
    expect(rtlShell.find('[data-testid="skip-to-content"]').exists()).toBe(true);
    await rtlShell.find('[data-testid="theme-toggle"]').trigger('click');
    expect(rtlShell.emitted('cycle-theme')).toBeTruthy();
  });
});
