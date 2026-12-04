Found 3 defects:

- **Test builds can talk to production Mowology.** `OWN_HOST_BUSINESSES` always includes `mowology.ca`, and `runtimeIttaiHost` accepts it without checking `BuildConfig.IS_TEST_TENANT`. A tenant-test build can therefore persist `mowology.ca` from a directory response and construct all subsequent API URLs against production.  
  [ServerConfig.kt:191](.../ServerConfig.kt:191), [ServerConfig.kt:194-201](.../ServerConfig.kt:194), [ServerConfig.kt:107-108](.../NativeAuthSession.kt:107)

- **The validator accepts non-URL host strings as valid HTTPS origins.** When `app_url` lacks `://`, line 196 prepends `https://`; thus a directory answer of `mowology.ca` is accepted despite not being an HTTPS origin.  
  [ServerConfig.kt:194-197](.../ServerConfig.kt:194)

- **A known business literally named “Ittai” loses its business title.** `showUnderWordmark` suppresses every Ittai-build business name equal to “Ittai”, with no distinction between the default “no business known” fallback and a real stored business name.  
  [BusinessName.kt:8-17](.../BusinessName.kt:8)

I found no alternate accepted host path in the supplied files: stored preferences, directory `app_url`, and token-response `tenantAppUrl` all pass through `runtimeIttaiHost`; userinfo, explicit ports, paths, queries, fragments, HTTP, and URI host lookalikes are rejected. Note that trailing-dot hosts are normalized and accepted (`mowology.ca.`), which violates a strict “exactly `mowology.ca`” interpretation but does not route to a different DNS name.