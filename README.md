# PREGUNNTAME

Plugin de WordPress/WooCommerce que descubre **qué información le falta a tus fichas de producto** y, más adelante, qué preguntan tus visitantes antes de no comprar.

> Estado: **0.2.0-dev**, en desarrollo. Probado en dos tiendas reales con 774 productos entre las dos.

## La idea

Un ecommerce sabe qué vende. No sabe **qué le preguntan y no puede responder**.

Google Search Console dice qué busca la gente para llegar. Analytics dice dónde abandona. Nada dice qué duda tenía el comprador en el momento exacto de decidir.

PREGUNNTAME cierra ese bucle:

```
preguntas del comprador → hueco de contenido detectado → corrección generada
          ↑                                                      ↓
      medición del efecto  ←  publicación en la ficha  ←  revisión humana
```

El asistente conversacional es el **sensor**, no el producto. El producto es la inteligencia de contenido que sale de él.

## Qué funciona hoy

Esta versión cubre la mitad de atrás del bucle, y lo hace **sin ninguna llamada a un modelo de IA**:

- Lectura del catálogo de WooCommerce por lotes, reanudable, con el tamaño de lote ajustado al límite de memoria del hosting.
- Normalización a un **documento canónico** por producto: hechos con fuente y confianza, fragmentos de texto, ejes de variación.
- Extracción de especificaciones escritas como `Etiqueta: valor` dentro de la descripción, que es como la mayoría de tiendas escribe su ficha técnica.
- **Auditoría heurística** contra packs de reglas por vertical, con tres estados: dato presente, dato débil (está en el texto pero no como atributo) y dato ausente.
- Panel con el ranking de carencias ordenado por impacto y la lista de fichas peor documentadas.
- Detección de contenido con patrones de inyección de prompt, que queda fuera del índice.

Lo que **no** hay todavía: widget en el escaparate, chat, backend SaaS, ni una sola petición saliente. Nada se envía fuera del servidor del comerciante.

## Decisiones de diseño que no se negocian

**Los datos volátiles no se almacenan.** Precio, precio rebajado y estado de stock nunca entran en el documento canónico ni se convertirán en embeddings. Se inyectan en el momento de cada petición. Así desaparece la clase entera de errores «el bot dijo que costaba 89 € y cuesta 129 €».

**Lista blanca para los metadatos, nunca lista negra.** Los campos `_meta` de WooCommerce contienen costes, márgenes y notas de proveedor. Una lista negra siempre se queda corta, y la primera vez que se quede corta será con el margen del comerciante camino de un modelo de lenguaje.

**La cantidad exacta de stock no se revela.** Se traduce a estado: disponible, pocas unidades, agotado.

**El texto nunca es dato estructurado.** Una línea que empieza por `Material:` sigue siendo texto libre. Para las afirmaciones de riesgo (certificaciones, impermeabilidad, compatibilidad, alérgenos) el motor exige un atributo y, si solo hay texto, lo marca como carencia débil con la recomendación de convertirlo. Esto no es purismo: en la UE, una afirmación falsa sobre las características de un producto puede constituir falta de conformidad frente al consumidor.

**Empuje por hooks, nunca sondeo por WP-Cron.** WP-Cron depende de las visitas al sitio y en tiendas de poco tráfico no se ejecuta con fiabilidad.

## Estructura

```
pregunntame/
├── pregunntame.php              arranque, requisitos, compatibilidad HPOS
├── uninstall.php                no borra nada salvo que se pida expresamente
├── includes/
│   ├── Plugin.php               cableado de hooks y sincronización incremental
│   ├── Install.php              esquema y migraciones
│   ├── Requirements.php         PHP 8.0+, WP 6.4+, WooCommerce 8.2+
│   ├── Catalog/
│   │   ├── ProductReader.php    lotes reanudables, control de memoria y tiempo
│   │   ├── ContentCleaner.php   limpieza de HTML de page builders, specs, inyección
│   │   ├── AttributeExtractor.php  atributos globales y locales → claves canónicas
│   │   ├── Normalizer.php       documento canónico + hash de invalidación
│   │   └── DocStore.php         persistencia, idioma y grupo de traducción
│   ├── Audit/
│   │   ├── RulePackRegistry.php carga de packs y detección de vertical
│   │   ├── RuleEngine.php       evaluación en tres estados
│   │   ├── GapStore.php         carencias y ranking agregado por impacto
│   │   └── AuditRunner.php      orquestación del escaneo
│   ├── Admin/                   menú, AJAX con nonce y capacidad, vistas
│   └── Support/                 autoloader propio, cola de trabajos, registro
├── data/rules/                  packs de reglas por vertical, en JSON
├── assets/admin/                JS sin dependencias y CSS
└── tests/test-engine.php        69 pruebas del motor, sin WordPress
```

## Packs de reglas

Los packs están en `data/rules/*.json`, fuera del código a propósito: son el activo que más crece con la experiencia de tiendas reales y deben poder ampliarse sin publicar una versión nueva.

Hoy: genérico, calzado, recambios, ciclismo, electrónica, cosmética y mobiliario.

Cada regla declara la duda del comprador que responde, qué evidencia la satisface, su peso en el vertical y si exige dato estructurado.

## Pruebas

```bash
php -f tests/test-engine.php
```

Ejecuta el pipeline real (limpieza → extracción → normalización → reglas) contra productos simulados, con stubs mínimos de WordPress y WooCommerce. No necesita una instalación de WordPress.

## Requisitos

PHP 8.0 o superior · WordPress 6.4 · WooCommerce 8.2 (compatible con HPOS)

## Roadmap

Cada fase depende de la evidencia obtenida en la anterior.

- [x] **Sprint 1** – Esqueleto, requisitos, esquema, compatibilidad HPOS
- [x] **Sprint 2** – Auditoría heurística y packs de reglas
- [x] **Sprint 3** – Ingesta y normalización del catálogo
- [ ] **Sprint 3.5** – Ámbito por regla dentro de un pack, y pack para tiendas de servicios
- [ ] **Sprint 4** – Context Engine y recuperación híbrida
- [ ] **Sprint 5** – Motor de respuesta con grounding y validador determinista
- [ ] **Sprint 6** – Caché semántica, pre-cómputo selectivo y enrutado de modelos
- [ ] **Sprint 7** – Widget del visitante, con Shadow DOM y presupuesto de 30 KB
- [ ] **Sprint 8** – Eventos, sesiones y holdout aleatorizado
- [ ] **Sprint 9** – Clustering de preguntas y detección de huecos observados
- [ ] **Sprint 10** – Generación y publicación de la corrección, con deshacer
- [ ] **Sprint 11** – Facturación, licencias y degradación elegante
- [ ] **Sprint 12** – RGPD, seguridad y defensa contra inyección de prompt

**Deliberadamente fuera del alcance:** búsqueda visual, A/B testing expuesto al cliente, WhatsApp vía BSP, memoria entre sesiones, bundles, postventa, marca blanca y cualquier otra plataforma que no sea WooCommerce.

### Lo que han cambiado las pruebas reales

Los sprints 3.5 y siguientes salieron de probar el plugin en tiendas de verdad, no de un plan de escritorio:

| Hallazgo | Tienda | Corrección |
|---|---|---|
| El vertical se detectaba usando las etiquetas de WooCommerce, que son marketing, no clasificación | Salón de belleza | Solo nombre y categorías. Corregido en 0.2.0 |
| Las especificaciones escritas como `Etiqueta: valor` en la descripción se ignoraban, y el informe reclamaba datos que sí estaban | Tienda de ciclismo | Parser de specs. Corregido en 0.2.0 |
| Un catálogo de servicios recibía reglas de mercancía física: SKU y marca para un corte de pelo | Salón de belleza | Pendiente: pack de servicios |
| Un pack aplica sus reglas a todo el vertical: se pedía certificación de seguridad a un timbre de bicicleta | Tienda de ciclismo | Pendiente: ámbito por regla |

## Licencia

GPL-2.0-or-later. Ver [LICENSE](LICENSE).
