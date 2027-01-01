import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { defineComponent, h } from 'vue';
import { UiDialog } from '../components/ui';

enableAutoUnmount(afterEach);

describe('UiDialog Accessibility & Unique ARIA IDs', () => {
  it('assigns distinct aria-labelledby and aria-describedby IDs across concurrent instances', () => {
    // Vue's useId is unique within a single app, as in the production shell.
    const wrapper = mount(
      defineComponent({
        render: () =>
          h('div', [
            h(UiDialog, {
              open: true,
              title: 'First Dialog',
              description: 'First description',
            }),
            h(UiDialog, {
              open: true,
              title: 'Second Dialog',
              description: 'Second description',
            }),
          ]),
      }),
    );
    const [firstDialog, secondDialog] = wrapper.findAll('[role="dialog"]');

    const firstTitleId = firstDialog.attributes('aria-labelledby');
    const secondTitleId = secondDialog.attributes('aria-labelledby');
    const firstDescId = firstDialog.attributes('aria-describedby');
    const secondDescId = secondDialog.attributes('aria-describedby');

    expect(firstTitleId).toBeTruthy();
    expect(secondTitleId).toBeTruthy();
    expect(firstTitleId).not.toBe(secondTitleId);

    expect(firstDescId).toBeTruthy();
    expect(secondDescId).toBeTruthy();
    expect(firstDescId).not.toBe(secondDescId);

    expect(firstDialog.get('h2').attributes('id')).toBe(firstTitleId);
    expect(secondDialog.get('h2').attributes('id')).toBe(secondTitleId);
    expect(firstDialog.get('p').attributes('id')).toBe(firstDescId);
    expect(secondDialog.get('p').attributes('id')).toBe(secondDescId);
  });

  it('omits aria-describedby when no description is provided and emits close on Escape', async () => {
    const wrapper = mount(UiDialog, {
      props: {
        open: true,
        title: 'Confirm Action',
      },
    });

    const dialog = wrapper.get('[role="dialog"]');
    expect(dialog.attributes('aria-modal')).toBe('true');
    expect(dialog.attributes('aria-describedby')).toBeUndefined();

    const closeBtn = wrapper.get('button[aria-label="Close"]');
    expect(closeBtn.classes()).toContain('min-h-11');
    expect(closeBtn.classes()).toContain('min-w-11');

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
