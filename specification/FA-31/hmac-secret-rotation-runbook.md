# Freemius webhook secret rotation runbook

**Why:** on 8 Dec HOSTING DevOps printed the three product secret keys into its own
session output on hs3. FlowMonk's webhook secret for each Freemius product is that
product's **secret key**. Freemius also uses that key to sign product-scope API calls, so
a copy is worth more than a webhook secret. Rotating is a separate change from FA-31 and
needs Alan's go. It needs no code and no deploy.

Products: 1330 (DEE), 5065 (Anti-Spam), 5623 (QPP). Do them **one product at a time**,
with both steps back to back.

## Before you start

- **Find where FlowMonk reads the secret.** This depends on the code that is live:
  - Production 4826dc5, or master with FA-31 only (d5edce5 or later on master): only the
    `products.hmac_secret` column, set on the FlowMonk products page.
  - develop (FA-27 onwards) once deployed: the Coolify env var `FREEMIUS_HMAC_{id}` wins,
    and the column is the fallback.
  If you're unsure, check the image tag in Coolify. On FA-27 builds, the products page shows
  whether a secret is set, from either source.
- **On 4826dc5, saving a product on the products page with the secret field empty wipes
  the stored secret.** After that, every webhook for the product fails with "HMAC secret
  not configured" (HTTP 500). Always type the secret when you save, and change nothing
  else. FA-27 fixed this (an empty field keeps the old value), but only once it is live.
- **Other places that hold the key:** check each one before you rotate.
  - `pass`;
  - the retired `webhook-verifier` in fullworks-workflow-helpers (`SECRET_1330`,
    `SECRET_5623`). Confirm it isn't deployed anywhere;
  - freemius-price-updater, if it was run with product scope.
  Plugin release deploys use the developer key, which this doesn't touch.

## Steps, per product

1. **Freemius:** Developer Dashboard > the product > Settings > Keys. Regenerate the
   secret key. If there is no regenerate option for the product secret key, stop. It's a
   Freemius support request; plan the timing with them.
2. **Store it at once:** put the new key in `pass` (`freemius/<product>/secret-key`, or the
   existing entry). Never paste it into a chat, a log or a commit.
3. **FlowMonk, straight away:**
   - **4826dc5 or FA-31-only:** FlowMonk UI > Drip Sequences > Products > edit the product.
     Paste the new key into "HMAC Secret", leave the other fields as they are, and save.
     No restart is needed: the secret is read on each webhook.
   - **develop builds:** set `FREEMIUS_HMAC_{id}` in Coolify and restart the app in Coolify.
     Both services restart, so check Listmonk afterwards. Also put the same key in the
     products page, so the fallback isn't stale.
4. **Check:** the next real webhook for the product logs "HMAC verification passed" and
   then "Webhook verified" in campaign-list-builder's log. Don't send test events from
   Freemius unless Alan agrees.
5. Update the other copies you found above, or confirm they're retired.

## What breaks in the gap, and for how long

- **The gap** runs from step 1 until step 3 is saved: about a minute if both are done
  together. On a develop build, add the restart, about another minute.
- During the gap, every webhook for that product fails with **401 "Invalid signature"**
  (logged as "HMAC verification failed"). For those events:
  - no Listmonk subscriber is created or updated, and no drip starts or changes;
  - on FA-27 builds, licence history isn't updated from the webhook.
- **Recovery:**
  - FA-27's nightly licence sync (03:15 UTC) catches licence state up on develop builds.
  - Subscriber intake for events in the gap isn't replayed by FlowMonk. Whether Freemius
    retries a failed delivery isn't known here; treat any event in the gap as possibly
    lost.
  - At current volumes (a few webhooks an hour per product) a one-minute gap will usually
    catch nothing.
- **Other users of the old key** fail from step 1 until they're updated.
- Webhooks for other products aren't affected.

## Rollback

There's no rollback to the old key: it's the one being retired. If step 3 fails, fix
step 3. Until then the product's webhooks keep failing with 401, and nothing else is
affected.
