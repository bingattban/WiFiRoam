import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  UiAlert,
  UiConfirmDialog,
  UiPagination,
  UiSelect,
  UiStatePanel,
  UiTable,
} from '../components/ui';
import { BRAND_IDENTITY, COLOR_TOKENS, TYPOGRAPHY_TOKENS } from '../design/tokens';
import { MESSAGES } from '../i18n/messages';
import GuestVoucherPortal from '../views/GuestVoucherPortal.vue';

afterEach(() => {
  vi.restoreAllMocks();
});

describe('Phase 20.1 — Visual Identity & Design Tokens', () => {
  it('defines unified Wi-Fi Roam bilingual identity with Western digits and no obsolete project names', () => {
    expect(BRAND_IDENTITY.slug).toBe('wifi-roam');
    expect(BRAND_IDENTITY.nameEn).toBe('Wi-Fi Roam');
    expect(BRAND_IDENTITY.nameAr).toBe('تجوال واي فاي');
    expect(BRAND_IDENTITY.digitSystem).toBe('western-0-9');
    expect(COLOR_TOKENS.brandPrimary).toBe('#0f766e');
    expect(TYPOGRAPHY_TOKENS.numericVariant).toBe('tabular-nums');

    const serializedMessages = JSON.stringify(MESSAGES).toLowerCase();
    expect(serializedMessages).not.toContain('radiusdesk');
    expect(serializedMessages).not.toContain('hadramout');
  });
});

describe('Phase 20.2 — Consolidated Reusable UI Components', () => {
  it('renders UiTable rows, loading, empty state, and UiPagination with Western digits', async () => {
    const columns = [
      { key: 'name', label: 'Network' },
      { key: 'bytes', label: 'Bytes', numeric: true },
    ];
    const rows = [
      { id: 1, name: 'Mukalla-1', bytes: '5.00 GB' },
      { id: 2, name: 'Ghayl-1', bytes: '2.50 GB' },
    ];

    const table = mount(UiTable, {
      props: { columns, rows, rowKey: 'id' },
    });
    expect(table.text()).toContain('Mukalla-1');
    expect(table.text()).toContain('5.00 GB');

    const emptyTable = mount(UiTable, {
      props: { columns, rows: [], rowKey: 'id', emptyTitle: 'No items yet' },
    });
    expect(emptyTable.text()).toContain('No items yet');

    const pager = mount(UiPagination, {
      props: { page: 1, pageSize: 2, totalItems: 5 },
    });
    expect(pager.text()).toContain('Page 1 of 3 (5)');
    await pager.get('[data-testid="pagination-next"]').trigger('click');
    expect(pager.emitted('update:page')).toEqual([[2]]);

    const select = mount(UiSelect, {
      props: {
        id: 'status-sel',
        label: 'Status',
        modelValue: '',
        placeholder: 'All',
        options: [{ value: 'ACTIVE', label: 'Active' }],
      },
    });
    await select.get('select').setValue('ACTIVE');
    expect(select.emitted('update:modelValue')).toEqual([['ACTIVE']]);
  });
});

describe('Phase 20.3 — Common UI States, Input Preservation, and Confirmation Dialog', () => {
  it('exercises delayed loading, failed response preserving input, empty, and confirmed success on GuestVoucherPortal', async () => {
    let resolveDelayed!: (value: Response) => void;
    const delayedPromise = new Promise<Response>((resolve) => {
      resolveDelayed = resolve;
    });

    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      // 1st call: delayed loading -> then network failure
      .mockImplementationOnce(() => delayedPromise)
      // 2nd call: not found (empty)
      .mockResolvedValueOnce(
        new Response(JSON.stringify({ data: { found: false } }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' },
        }),
      )
      // 3rd call: confirmed backend success
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            data: {
              found: true,
              status: 'ACTIVE',
              remaining_bytes: 5_000_000_000,
              remaining_seconds: 3600,
              credential_mode: 'CODE_ONLY',
              expires_at_utc: null,
            },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        ),
      );

    const wrapper = mount(GuestVoucherPortal, {
      props: { locale: 'en', messages: MESSAGES.en.guest },
    });

    await wrapper.get('#guest-voucher-code').setValue('WR-2026-9999');
    await wrapper.get('form').trigger('submit');

    // Delayed loading state is active; no false success displayed
    expect(
      wrapper
        .findAll('[role="status"]')
        .map((n) => n.text())
        .join(' '),
    ).toContain(MESSAGES.en.guest.checking);
    expect(wrapper.text()).not.toContain('5.00 GB');

    // Resolve with 500 error -> error alert shown AND input value is preserved!
    resolveDelayed(new Response('Server Error', { status: 500 }));
    await flushPromises();
    expect(wrapper.find('[role="alert"]').text()).toContain(MESSAGES.en.guest.errorGeneric);
    expect((wrapper.get('#guest-voucher-code').element as HTMLInputElement).value).toBe(
      'WR-2026-9999',
    );

    // Retry -> empty (not found) state
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain(MESSAGES.en.guest.errorGeneric);

    // Retry -> actual confirmed backend success
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(fetchMock).toHaveBeenCalledTimes(3);
    expect(wrapper.text()).toContain('5.00 GB');
    expect(wrapper.text()).toContain('ACTIVE');
  });

  it('renders accessible UiAlert, UiStatePanel, and UiConfirmDialog for sensitive actions', async () => {
    const alert = mount(UiAlert, {
      props: { tone: 'danger', title: 'Error', message: 'Transfer blocked' },
    });
    expect(alert.attributes('role')).toBe('alert');

    const panel = mount(UiStatePanel, {
      props: { state: 'error', title: 'Failed to load', actionLabel: 'Retry' },
    });
    await panel.get('button').trigger('click');
    expect(panel.emitted('action')).toHaveLength(1);

    const dialog = mount(UiConfirmDialog, {
      props: {
        open: true,
        title: 'Archive Statement',
        message: 'This action creates an immutable archive.',
        confirmLabel: 'Confirm Archive',
        cancelLabel: 'Cancel',
        tone: 'danger',
      },
    });
    expect(dialog.find('[role="dialog"]').exists()).toBe(true);
    await dialog.findAll('button')[2].trigger('click');
    expect(dialog.emitted('confirm')).toHaveLength(1);
  });
});
