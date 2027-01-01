# handson-tools: kurze Adressen für die Kalender

**Bitte in `hands-on-leipzig/handson-tools` einbauen und ausrollen, bevor der FLOW-Teil nach `main` geht.**

## Worum es geht

FLOW bietet Kalender zum Abonnieren an. Bisher heißt die Adresse `https://handson.tools/api/calendar/challenge.ics`, künftig `https://handson.tools/kalender/challenge`.

Das Gateway soll `/kalender/{name}` ohne Weiterleitung an `/api/calendar/{name}.ics` des passenden FLOW durchreichen:

| Anfrage | Ziel |
|---|---|
| `handson.tools/kalender/challenge` | FLOW Produktion |
| `test.handson.tools/kalender/challenge` | FLOW Test |
| `dev.handson.tools/kalender/challenge` | FLOW Dev |

- Mit und ohne `.ics` am Ende.
- Die Abfrage `?abo=…` muss mitgehen, daran zählt FLOW die Abos.
- `/kalender` ohne Namen liefert alle Veranstaltungen.
- Welche Namen es gibt, weiß nur FLOW. Unbekannte beantwortet FLOW mit 404.
- Die alten Adressen unter `/api/calendar…` laufen unverändert weiter.

## Nach dem Ausrollen prüfen

Diese drei müssen `text/calendar` liefern. Vorher kommt `text/html`.

```bash
for h in handson.tools test.handson.tools dev.handson.tools; do curl -sI "https://$h/kalender/challenge" | grep -i content-type; done
```

`alle`, `deutschland`, `oesterreich`, `schweiz`, `future5` und `future8` kennt FLOW erst mit dem neuen Stand. Bis dahin ist dort 404 richtig.

## Änderung

Nur `src/resolve.js` und die Tests dazu. Gegen den Stand von `main` am 01.01.2027 geprüft: Alle 21 Tests in `src/resolve.test.js` bestehen, 3 davon sind neu. Das laufende Gateway wurde damit nicht ausprobiert.

```diff
--- a/src/resolve.js
+++ b/src/resolve.js
@@ -16,6 +16,9 @@
   'sanctum', 'legacy', 'output',
 ]);
 
+/** App subdomains that lead to a FLOW instance and so have the calendars too. */
+const FLOW_SLUGS = new Set(['flow', 'dev', 'test']);
+
 /** Served by the gateway itself. Blocking them here stops FLOW's worker from being proxied onto the apex. */
 const BLOCKED_APEX_FILES = [
   /^\/sw\.js$/i,
@@ -77,6 +80,17 @@
   return { kind: 'unknown', hostname, slug: null };
 }
 
+/**
+ * Calendar subscription: /kalender/{name}, with or without .ics, is FLOW's
+ * /api/calendar/{name}.ics. FLOW knows the names and answers 404 for others.
+ * The query carries the subscription id (?abo=…) and has to arrive.
+ */
+function calendarDecision(target, pathname, search) {
+  const name = (restPath(pathname) || '/alle').slice(1).replace(/\.ics$/i, '');
+  if (!/^[a-z0-9_]+$/i.test(name)) return { type: 'block' };
+  return { type: 'proxy', target, path: appendSearch(`/api/calendar/${name}.ics`, search) };
+}
+
 function appBySlug(apps, slug) {
   return (apps || []).find((app) => app.slug === slug) || null;
 }
@@ -121,6 +135,9 @@
     if ((app.mode || 'proxy') === 'redirect') {
       return { type: 'redirect', url: appendSearch(`${target}${path}`, search), permanent: true };
     }
+    if (FLOW_SLUGS.has(app.slug) && firstSegment(pathname) === 'kalender') {
+      return calendarDecision(originOf(target), pathname, search);
+    }
     return { type: 'proxy', target: originOf(target), path: null };
   }
 
@@ -134,6 +151,8 @@
   if (GATEWAY_PREFIXES.has(segment)) return { type: 'gateway' };
   if (isBlockedApexFile(pathname)) return { type: 'block' };
 
+  if (segment === 'kalender') return calendarDecision(apexOrigin, pathname, search);
+
   if (segment === 's') {
     const rest = restPath(pathname);
     if (!rest || rest === '/') return { type: 'index' };
@@ -176,7 +195,7 @@
     ...GATEWAY_PREFIXES,
     ...PLANNER_PREFIXES,
     'www', 's', 'api', 'assets', 'build', 'storage', 'carousel',
-    'public-schedule', 'scores', 'favicon.ico', 'hot.png', 'app.css', 'glass', 'icons',
+    'public-schedule', 'scores', 'kalender', 'favicon.ico', 'hot.png', 'app.css', 'glass', 'icons',
   ]);
 }
 
--- a/src/resolve.test.js
+++ b/src/resolve.test.js
@@ -157,3 +157,34 @@
     assert.equal(isValidSlug('-rg'), false);
   });
 });
+
+describe('calendar subscriptions', () => {
+  it('proxies /kalender/{name} to the calendar of the matching FLOW', () => {
+    for (const [host, origin] of [
+      ['handson.tools', 'https://flow.hands-on-technology.org'],
+      ['flow.handson.tools', 'https://flow.hands-on-technology.org'],
+      ['dev.handson.tools', 'https://dev.flow.hands-on-technology.org'],
+    ]) {
+      for (const path of ['/kalender/challenge', '/kalender/challenge.ics']) {
+        assert.deepEqual(decide(host, path, '?abo=abc'), {
+          type: 'proxy',
+          target: origin,
+          path: '/api/calendar/challenge.ics?abo=abc',
+        });
+      }
+    }
+  });
+
+  it('serves all events without a name and blocks anything else', () => {
+    assert.equal(decide('handson.tools', '/kalender').path, '/api/calendar/alle.ics');
+    assert.equal(decide('handson.tools', '/kalender/').path, '/api/calendar/alle.ics');
+    assert.equal(decide('handson.tools', '/kalender/a/b').type, 'block');
+    assert.equal(decide('handson.tools', '/kalender/%2e%2e').type, 'block');
+  });
+
+  it('leaves other apps and similar event links alone', () => {
+    assert.equal(decide('rg.handson.tools', '/kalender/challenge').path, null);
+    assert.equal(decide('handson.tools', '/kalenderstadt').path, null);
+    assert.equal(isValidSlug('kalender'), false);
+  });
+});
```
