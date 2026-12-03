/**
 * React Query bindings for the settings screens.
 *
 * Every write returns the refreshed list, so a mutation seeds the cache with the
 * server's answer instead of triggering a second GET — the same rule the device
 * screens follow. Validation failures (`422` + `errors` per key) are left to the
 * form: it renders them next to the input, so the toast would only be noise.
 */

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';

import { PanelApiError } from '@/api/client';
import { sessionQueryKey } from '@/features/auth/useSession';
import { metaQueryKey } from '@/features/devices/useDevices';

import {
  createApiKey,
  createCategory,
  createCompany,
  createField,
  createSource,
  createUser,
  deleteApiKey,
  deleteCategory,
  deleteCompany,
  deleteField,
  deleteSource,
  deleteUser,
  fetchApiKeys,
  fetchCategories,
  fetchColumns,
  fetchCompanies,
  fetchFields,
  fetchMaintenance,
  fetchPermissions,
  fetchSettings,
  fetchSources,
  fetchUsers,
  moveSource,
  renameCategory,
  reorderFields,
  resetColumns,
  restoreDefaultCategories,
  rotateApiKey,
  runMigrations,
  saveColumns,
  savePermissions,
  saveSettings,
  updateApiKey,
  updateField,
  updateSource,
  updateUser,
  type ApiKeyCreated,
  type ApiKeyInput,
  type CategoriesPayload,
  type CategoryKind,
  type ColumnsInput,
  type ColumnsPayload,
  type CompaniesPayload,
  type FieldsPayload,
  type FieldInput,
  type MaintenancePayload,
  type MigrationRun,
  type PermissionsInput,
  type PermissionsPayload,
  type SettingsPatchBody,
  type SettingsPayload,
  type SourceInput,
  type SourceMoveResponse,
  type SourcesPayload,
  type UserCreateInput,
  type UsersPayload,
  type UserUpdateInput,
} from './api';

export const settingsQueryKey = ['settings', 'core'] as const;
export const settingsSourcesQueryKey = ['settings', 'sources'] as const;
export const settingsFieldsQueryKey = ['settings', 'fields'] as const;
export const settingsKeysQueryKey = ['settings', 'api-keys'] as const;
export const settingsUsersQueryKey = ['settings', 'users'] as const;
export const settingsCompaniesQueryKey = ['settings', 'companies'] as const;
export const settingsCategoriesQueryKey = ['settings', 'categories'] as const;
export const settingsMaintenanceQueryKey = ['settings', 'maintenance'] as const;
export const settingsPermissionsQueryKey = ['settings', 'permissions'] as const;
export const settingsColumnsQueryKey = ['settings', 'columns'] as const;

function messageOf(error: unknown, fallback: string): string {
  return error instanceof PanelApiError ? error.message : fallback;
}

/** 422 with per-key `errors` is rendered by the form, not by a toast. */
function isFieldLevel(error: unknown): boolean {
  return error instanceof PanelApiError && error.isValidation;
}

export function useSettings() {
  return useQuery({
    queryKey: settingsQueryKey,
    queryFn: fetchSettings,
    staleTime: 30_000,
  });
}

export function useSettingsSources() {
  return useQuery({
    queryKey: settingsSourcesQueryKey,
    queryFn: fetchSources,
    staleTime: 30_000,
  });
}

export function useSettingsFields() {
  return useQuery({
    queryKey: settingsFieldsQueryKey,
    queryFn: fetchFields,
    staleTime: 30_000,
  });
}

/** Installation-wide grid layout (Settings → Columns). */
export function useSettingsColumns() {
  return useQuery({
    queryKey: settingsColumnsQueryKey,
    queryFn: fetchColumns,
    staleTime: 30_000,
  });
}

/**
 * Save / reset the grid layout.
 *
 * Both write the whole refreshed payload into the cache and invalidate `/meta`:
 * the grid's `in_grid` flags and column order come from there, so every other
 * screen picks the change up on its next render.
 */
export function useColumnMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const seed = (payload: ColumnsPayload) => {
    queryClient.setQueryData(settingsColumnsQueryKey, payload);
    void queryClient.invalidateQueries({ queryKey: metaQueryKey });
  };

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('set_error'), { description: messageOf(error, '') });
  };

  const save = useMutation({
    mutationFn: (input: ColumnsInput) => saveColumns(input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const reset = useMutation({
    mutationFn: () => resetColumns(),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_columns_reset'));
    },
    onError,
  });

  return { save, reset };
}

export function useApiKeys() {
  return useQuery({
    queryKey: settingsKeysQueryKey,
    queryFn: fetchApiKeys,
    staleTime: 30_000,
  });
}

export function useSettingsUsers(enabled: boolean) {
  return useQuery({
    queryKey: settingsUsersQueryKey,
    queryFn: fetchUsers,
    enabled,
    staleTime: 30_000,
  });
}

/** Company registry (Settings → Companies, superadmin). */
export function useCompanies(enabled: boolean) {
  return useQuery({
    queryKey: settingsCompaniesQueryKey,
    queryFn: fetchCompanies,
    enabled,
    staleTime: 30_000,
  });
}

export function usePermissions(enabled: boolean) {
  return useQuery({
    queryKey: settingsPermissionsQueryKey,
    queryFn: fetchPermissions,
    enabled,
    staleTime: 30_000,
  });
}

export function useMaintenance() {
  return useQuery({
    queryKey: settingsMaintenanceQueryKey,
    queryFn: fetchMaintenance,
    staleTime: 15_000,
  });
}

export function useSaveSettings() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  return useMutation({
    mutationFn: (body: SettingsPatchBody) => saveSettings(body),
    onSuccess: ({ payload, saved }: { payload: SettingsPayload; saved: string[] }) => {
      queryClient.setQueryData(settingsQueryKey, payload);
      // `assets.*` and `ui.spa_enabled` change what `/meta` publishes.
      void queryClient.invalidateQueries({ queryKey: metaQueryKey });
      toast.success(t('set_saved'), {
        description: saved.length === 0 ? undefined : saved.join(', '),
      });
    },
    onError: (error: unknown) => {
      if (isFieldLevel(error)) {
        return;
      }
      toast.error(t('set_error'), { description: messageOf(error, '') });
    },
  });
}

/** Create / update / delete for the provenance list. */
export function useSourceMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const seed = (payload: SourcesPayload) => {
    queryClient.setQueryData(settingsSourcesQueryKey, payload);
    // The settings form and the API-key drawer both read the source list.
    void queryClient.invalidateQueries({ queryKey: settingsQueryKey });
    void queryClient.invalidateQueries({ queryKey: settingsKeysQueryKey });
    void queryClient.invalidateQueries({ queryKey: metaQueryKey });
  };

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('save_failed'), { description: messageOf(error, '') });
  };

  const create = useMutation({
    mutationFn: (input: SourceInput) => createSource(input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const update = useMutation({
    mutationFn: ({ slug, input }: { slug: string; input: Omit<SourceInput, 'slug'> }) => updateSource(slug, input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const remove = useMutation({
    mutationFn: (slug: string) => deleteSource(slug),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_delete'));
    },
    onError,
  });

  const move = useMutation({
    mutationFn: ({ from, to }: { from: string; to: string }): Promise<SourceMoveResponse> => moveSource(from, to),
    onSuccess: ({ payload, result }) => {
      seed(payload);
      toast.success(t('set_source_moved'), {
        description: t('set_source_moved_detail', {
          assets: result.assets,
          keys: result.api_keys,
        }),
      });
    },
    onError,
  });

  return { create, update, remove, move };
}

/** Load and save the role matrix; a save also refreshes the session flags. */
export function usePermissionMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  return useMutation({
    mutationFn: (input: PermissionsInput): Promise<PermissionsPayload> => savePermissions(input),
    onSuccess: (payload) => {
      queryClient.setQueryData(settingsPermissionsQueryKey, payload);
      // The current user's own flags may have changed, and the sidebar/tabs read
      // them from the session payload.
      void queryClient.invalidateQueries({ queryKey: sessionQueryKey });
      void queryClient.invalidateQueries({ queryKey: metaQueryKey });
      // Custom-field rows share `editable_roles` with the Fields tab.
      void queryClient.invalidateQueries({ queryKey: settingsFieldsQueryKey });
      toast.success(t('set_saved'));
    },
    onError: (error: unknown) => {
      if (isFieldLevel(error)) {
        return;
      }
      toast.error(t('set_error'), { description: messageOf(error, '') });
    },
  });
}

/** Create / update / delete / reorder for the custom-field definitions. */
export function useFieldMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const seed = (payload: FieldsPayload) => {
    queryClient.setQueryData(settingsFieldsQueryKey, payload);
    // `/meta` publishes the field list the device form renders.
    void queryClient.invalidateQueries({ queryKey: metaQueryKey });
  };

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('save_failed'), { description: messageOf(error, '') });
  };

  const create = useMutation({
    mutationFn: (input: FieldInput) => createField(input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const update = useMutation({
    mutationFn: ({ id, input }: { id: number; input: FieldInput }) => updateField(id, input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const remove = useMutation({
    mutationFn: (id: number) => deleteField(id),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_delete'));
    },
    onError,
  });

  const reorder = useMutation({
    mutationFn: (ids: number[]) => reorderFields(ids),
    onSuccess: (payload) => {
      seed(payload);
    },
    onError,
  });

  return { create, update, remove, reorder };
}

/** API keys: create, edit scopes, rotate the token, delete. */
export function useApiKeyMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('save_failed'), { description: messageOf(error, '') });
  };

  const create = useMutation({
    // A successful create returns the token exactly once, so it stays in the
    // mutation result for the "copy it now" panel instead of a toast.
    mutationFn: (input: ApiKeyInput): Promise<ApiKeyCreated> => createApiKey(input),
    onSuccess: ({ payload }) => {
      queryClient.setQueryData(settingsKeysQueryKey, payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const update = useMutation({
    mutationFn: ({ id, input }: { id: number; input: ApiKeyInput }) => updateApiKey(id, input),
    onSuccess: (payload) => {
      queryClient.setQueryData(settingsKeysQueryKey, payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const rotate = useMutation({
    mutationFn: (id: number): Promise<ApiKeyCreated> => rotateApiKey(id),
    onSuccess: ({ payload }) => {
      queryClient.setQueryData(settingsKeysQueryKey, payload);
      toast.success(t('set_key_rotate'));
    },
    onError,
  });

  const remove = useMutation({
    mutationFn: (id: number) => deleteApiKey(id),
    onSuccess: (payload) => {
      queryClient.setQueryData(settingsKeysQueryKey, payload);
      toast.success(t('set_key_delete'));
    },
    onError,
  });

  return { create, update, rotate, remove };
}

/**
 * Roster writes: create, change role/company, remove.
 *
 * Every answer is the actor's refreshed, already-scoped payload, so the list
 * never briefly shows a row the caller may not manage. The server is the
 * authority for the role ceiling and the company scope (`403`/`404`), which the
 * toast reports verbatim.
 */
export function useUserMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const seed = (payload: UsersPayload) => {
    queryClient.setQueryData(settingsUsersQueryKey, payload);
  };

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('set_error'), { description: messageOf(error, '') });
  };

  const create = useMutation({
    mutationFn: (input: UserCreateInput) => createUser(input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const update = useMutation({
    mutationFn: ({ email, input }: { email: string; input: UserUpdateInput }) => updateUser(email, input),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const remove = useMutation({
    mutationFn: (email: string) => deleteUser(email),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_delete'));
    },
    onError,
  });

  return { create, update, remove };
}

/**
 * Company registry writes.
 *
 * A create/delete changes the options of the Users add form, so the roster is
 * invalidated as well; the registry itself is seeded from the answer.
 */
export function useCompanyMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const seed = (payload: CompaniesPayload) => {
    queryClient.setQueryData(settingsCompaniesQueryKey, payload);
    void queryClient.invalidateQueries({ queryKey: settingsUsersQueryKey });
  };

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('save_failed'), { description: messageOf(error, '') });
  };

  const create = useMutation({
    mutationFn: (name: string) => createCompany(name),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const remove = useMutation({
    mutationFn: (name: string) => deleteCompany(name),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_delete'));
    },
    onError,
  });

  return { create, remove };
}

/**
 * Inventory category registry (superadmin).
 *
 * `enabled` lets the tab defer the request until it is actually opened, the way
 * the companies tab does.
 */
export function useCategories(enabled: boolean) {
  return useQuery({
    queryKey: settingsCategoriesQueryKey,
    queryFn: fetchCategories,
    enabled,
    staleTime: 30_000,
  });
}

/**
 * Category registry writes.
 *
 * A create/rename/delete changes the options of the Assets and Systems forms, so
 * `/meta` is invalidated (it carries `inventoryCategories`) together with the
 * inventory lists — a rename or a reassign rewrites the rows they show.
 */
export function useCategoryMutations() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  const seed = (payload: CategoriesPayload) => {
    queryClient.setQueryData(settingsCategoriesQueryKey, payload);
    void queryClient.invalidateQueries({ queryKey: metaQueryKey });
    void queryClient.invalidateQueries({ queryKey: ['inventory'] });
  };

  const onError = (error: unknown) => {
    if (isFieldLevel(error)) {
      return;
    }
    toast.error(t('save_failed'), { description: messageOf(error, '') });
  };

  const create = useMutation({
    mutationFn: (input: { kind: CategoryKind; name: string }) => createCategory(input.kind, input.name),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const update = useMutation({
    mutationFn: (input: { id: number; name: string }) => renameCategory(input.id, input.name),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_saved'));
    },
    onError,
  });

  const remove = useMutation({
    mutationFn: (input: { id: number; reassignTo: string | null }) => deleteCategory(input.id, input.reassignTo),
    onSuccess: (payload) => {
      seed(payload);
      toast.success(t('set_delete'));
    },
    onError,
  });

  /**
   * "Re-add default categories". Additive on the server, so no confirmation is
   * needed for the data; the tab still asks, because the shipped name of a
   * renamed default comes back as an extra row.
   */
  const restoreDefaults = useMutation({
    mutationFn: restoreDefaultCategories,
    onSuccess: ({ payload, run }) => {
      seed(payload);
      if (run.added === 0 && run.relabelled === 0) {
        toast.success(t('set_category_defaults_none'));
        return;
      }
      toast.success(t('set_category_defaults_done', { added: run.added, relabelled: run.relabelled }));
    },
    onError,
  });

  return { create, update, remove, restoreDefaults };
}

/** `POST /settings/maintenance/migrate`; the dry run is the default action. */
export function useMigration() {
  const queryClient = useQueryClient();
  const { t } = useTranslation();

  return useMutation({
    mutationFn: (dryRun: boolean): Promise<{ payload: MaintenancePayload; run: MigrationRun }> => runMigrations(dryRun),
    onSuccess: ({ payload, run }) => {
      queryClient.setQueryData(settingsMaintenanceQueryKey, payload);
      toast.success(t('set_maint_applied'), {
        description: `${run.applied.length} / ${run.applied.length + run.skipped.length}`,
      });
    },
    onError: (error: unknown) => {
      toast.error(t('set_maint_run'), { description: messageOf(error, '') });
    },
  });
}
