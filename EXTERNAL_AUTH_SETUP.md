# Integrazione LDAP e OIDC/Keycloak

## LDAP

LDAP è disattivato di default. Puoi configurarlo da **Gestione → Autenticazione**.
Le variabili ambiente restano disponibili come fallback:

```env
REQ_LDAP_ENABLED=true
REQ_LDAP_HOST=ldap.example.local
REQ_LDAP_PORT=636
REQ_LDAP_ENCRYPTION=ldaps
REQ_LDAP_PROTOCOL_VERSION=3
REQ_LDAP_URI=
REQ_LDAP_BASE_DN=DC=example,DC=local
REQ_LDAP_BIND_DN=CN=svc-requisiti,OU=Service Accounts,DC=example,DC=local
REQ_LDAP_BIND_PASSWORD=...
REQ_LDAP_USER_FILTER=(sAMAccountName={username})
REQ_LDAP_DEFAULT_ROLE=utente
```

`REQ_LDAP_URI` è opzionale e sovrascrive host/porta/cifratura se valorizzato.
Valori cifratura ammessi: `none`, `starttls`, `ldaps`.
Il filtro utente deve sempre contenere `{username}`. Esempi validi: `(uid={username})`, `(sAMAccountName={username})`, `(&(objectClass=person)(uid={username}))`.
Non usare filtri generici come `(objectClass=*)`, perché il login deve trovare un solo DN utente.

Da **Gestione → Autenticazione** puoi usare **Test connessione LDAP**:
- verifica connessione verso host/porta o URI avanzata;
- applica la versione protocollo configurata;
- verifica StartTLS se selezionato;
- esegue bind con DN/password di servizio o bind anonimo;
- prova a leggere il Base DN se configurato.

Sempre da **Gestione → Autenticazione** puoi usare **Cerca utente LDAP**:
- salva prima i valori correnti del form;
- applica il filtro configurato sostituendo `{username}`;
- mostra filtro effettivo, DN trovato e attributi mappati;
- aiuta a distinguere errori di connessione/bind da errori di Base DN, filtro o attributi.

Attributi configurabili:

```env
REQ_LDAP_ATTR_USERNAME=sAMAccountName
REQ_LDAP_ATTR_EMAIL=mail
REQ_LDAP_ATTR_FIRST_NAME=givenName
REQ_LDAP_ATTR_LAST_NAME=sn
```

Note:
- usare preferibilmente `ldaps://`;
- dopo la modifica del `Dockerfile` serve ricostruire il container per installare l'estensione PHP `ldap`;
- il primo login LDAP crea automaticamente l'utente locale e gli assegna il ruolo `REQ_LDAP_DEFAULT_ROLE`.

## OIDC / Keycloak

OIDC è disattivato di default. Puoi configurarlo da **Gestione → Autenticazione**.
Le variabili ambiente restano disponibili come fallback. Per Keycloak:

```env
REQ_OIDC_ENABLED=true
REQ_OIDC_ISSUER=https://keycloak.example.local/realms/NOME_REALM
REQ_OIDC_CLIENT_ID=requisiti-sec
REQ_OIDC_CLIENT_SECRET=...
REQ_OIDC_REDIRECT_URI=https://app.example.local/auth/oidc_callback.php
REQ_OIDC_DEFAULT_ROLE=utente
```

Configurazione client Keycloak:
- Client type: `OpenID Connect`;
- Access type: confidential;
- Valid redirect URI: `https://app.example.local/auth/oidc_callback.php`;
- Standard flow: enabled;
- Scope minimo: `openid profile email`.

Installare le dipendenze con `composer install --working-dir=webapp --no-dev`.
La build Docker le installa anche in `/opt/requisiti-deps/vendor`; il deploy
può montarle su `/var/www/html/vendor` quando la sorgente è bind-mounted.

Il login nativo usa `jumbojett/openid-connect-php`, bloccato da composer.lock:
validazione firma e claim del token, issuer, audience, scadenza, nonce,
state monouso e PKCE S256. Configurare il client Keycloak confidential
con PKCE S256 e il callback esatto. HTTPS viene sempre verificato.

L'identità è `issuer|sub`: i profili esistenti conservano ID, nomi e ruoli.
Non vengono collegati account tramite email o username. Una nuova identità
crea un profilo distinto con nome tecnico stabile e ruolo configurato;
un profilo disabilitato non viene ricreato. I privilegi vengono ricaricati
dal database a ogni richiesta, incluse revoche e disabilitazioni.

Non serve OAuth2 Proxy né un auto_prepend_file per Requisiti: il reverse
proxy deve soltanto inoltrare HTTPS all'applicazione, mantenendo WAF e TLS.
La pagina nativa di login offre l'accesso Keycloak; il logout applicativo
chiude la sessione Requisiti (non tutte le sessioni SSO del realm).
Salvare i segreti soltanto nell'impostazione riservata o nell'ambiente,
mai nel repository. Non registrare query del callback nei log dei proxy
né nel formato access log Apache. Conservare le sessioni PHP in un volume
persistente riservato per non interrompere accessi nei deploy.

Da **Gestione → Autenticazione** puoi usare **Test connessione OIDC**:
- verifica la discovery `.well-known/openid-configuration`;
- controlla che l'issuer restituito coincida;
- controlla la presenza di authorization endpoint, token endpoint, userinfo endpoint e JWKS URI;
- segnala se manca il Client ID.

### Deploy e verifica

- La configurazione amministrativa OIDC è la fonte corrente: issuer HTTPS,
  client confidential, secret riservato, callback esatto e ruolo default.
- Eseguire `docker build -f docker/php/Dockerfile -t requisiti-native .` e
  `docker run --rm -v "$PWD:/src:ro" requisiti-native php /src/tests/native_oidc_test.php`.
- `docker/compose.native.yml` è un override opzionale per il solo hop TLS:
  creare `runtime/php-sessions` con proprietario UID/GID33 e permessi0700,
  valorizzare `REQ_TLS_CERT` e `REQ_TLS_KEY`, poi usare insieme al compose
  principale. Consentire la porta8445 solo al WAF; la porta8089 resta locale.
- Prima del passaggio salvare DB, configurazioni, client Keycloak e sessioni.
  Aggiungere inizialmente il callback nativo mantenendo quello precedente.
  Verificare discovery, TLS, rifiuto callback non valido, accesso utente e AI.
- Soltanto dopo il login verificato rimuovere gateway/bridge e il callback
  precedente. Nessun cambiamento ai ruoli deve dipendere dal deploy.
- Ritorno: ripristinare prima il client Keycloak salvato, poi impostazioni
  OIDC, compose e bridge precedenti, ricreando solo il servizio Requisiti e
  ripristinando le sessioni. Non sovrascrivere il DB applicativo completo:
  ordini, allegati e aggiornamenti successivi devono restare conservati.

## Sicurezza

- In produzione usare HTTPS e `REQ_SESSION_SECURE=true`.
- Ruoli e permessi restano gestiti localmente dalla RBAC applicativa.
- Gli utenti esterni sono tracciati in `utenti.auth_provider` e `utenti.external_id`.
