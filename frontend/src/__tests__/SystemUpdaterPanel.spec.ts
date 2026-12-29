import { describe, expect, it, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import SystemUpdaterPanel from '../portals/admin/components/admin/SystemUpdaterPanel.vue';

describe('SystemUpdaterPanel (Steps 25.4 & 25.5)', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
  });

  it('blocks unauthorized users and hides update/rollback forms', () => {
    const wrapper = mount(SystemUpdaterPanel, {
      props: {
        authorized: false,
      },
    });

    expect(wrapper.text()).toContain('super_admin');
    expect(wrapper.find('#updater-target-version').exists()).toBe(false);
    expect(wrapper.find('#rollback-mode').exists()).toBe(false);
  });

  it('loads updater status and displays recovery hold indicator for authorized super_admin', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: async () => ({
          data: {
            current_version: '1.0.0-alpha.2',
            host_execution_available: true,
            host_releases: {
              candidate: {
                version: '1.0.0-alpha.3',
                source_sha: 'a'.repeat(40),
                artifact_sha256: 'b'.repeat(64),
              },
              previous: {
                version: '1.0.0-alpha.1',
                source_sha: 'c'.repeat(40),
                artifact_sha256: 'd'.repeat(64),
              },
            },
            trusted_provenance_issuers: ['https://github.com/bingattban/WiFiRoam'],
            update_in_progress: false,
            recovery_grant_hold_active: true,
            pending_outbox_count: 0,
            recent_runs: [
              {
                run_uuid: 'run-1',
                operation_type: 'SCHEMA_RECOVERY',
                status: 'ROLLED_BACK',
                from_version: '1.0.0-alpha.2',
                target_version: '1.0.0-alpha.1',
                release_tag: 'v1.0.0-alpha.1',
                backup_encrypted: true,
                backup_verified: true,
                post_update_health_passed: true,
                schema_compatible: true,
                failure_code: null,
                failure_summary: null,
                started_at_utc: '2026-12-19T20:00:00Z',
                completed_at_utc: '2026-12-19T20:00:02Z',
              },
            ],
          },
        }),
      }),
    );

    const wrapper = mount(SystemUpdaterPanel, {
      props: {
        authorized: true,
        authToken: 'test-token',
        autoLoad: true,
      },
    });

    await flushPromises();

    expect(wrapper.text()).toContain('1.0.0-alpha.2');
    expect(wrapper.text()).toContain('RECOVERY GRANT HOLD ACTIVE');
    expect(wrapper.text()).toContain('SCHEMA_RECOVERY');
    expect(wrapper.find('#updater-target-version').exists()).toBe(true);
    expect(wrapper.find('#rollback-mode').exists()).toBe(true);
  });
  it('does not expose update or rollback actions when host execution is unqualified', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: true,
        json: async () => ({
          data: {
            current_version: '1.0.0-alpha.1',
            host_execution_available: false,
            recovery_grant_hold_active: false,
            recent_runs: [],
          },
        }),
      }),
    );
    const wrapper = mount(SystemUpdaterPanel, {
      props: { authorized: true, authToken: 'test-token', autoLoad: true },
    });
    await flushPromises();
    expect(wrapper.text()).toContain('not qualified yet');
    expect(wrapper.find('#updater-target-version').exists()).toBe(false);
    expect(wrapper.find('#rollback-mode').exists()).toBe(false);
  });
});
