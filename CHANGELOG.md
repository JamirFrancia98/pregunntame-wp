# Registro de cambios

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/).

## [0.2.0-dev] — 2026-12-03

Las cuatro correcciones salieron de probar la 0.1.0 en dos tiendas reales.

### Añadido
- Extracción de especificaciones escritas como `Etiqueta: valor` dentro de la
  descripción, que es como la mayoría de tiendas escribe su ficha técnica.
  Sin esto el informe reclamaba el peso y el material de productos que sí los
  indicaban, que es el error que destruye la confianza en el informe entero.
- Tercer estado en la evaluación de reglas: carencia **débil**, para el dato
  que existe en el texto pero no como atributo. Pesa la mitad y produce la
  recomendación más accionable del producto.
- Sinónimos de talla para cascos («circunferencia de la cabeza») y patrones de
  compatibilidad en el pack de ciclismo.

### Corregido
- El detector de vertical usaba las etiquetas de WooCommerce. Una etiqueta
  «maquillaje» en un paquete de fotos de graduación activaba el pack de
  cosmética y le pedía su lista de ingredientes. Ahora solo nombre y categorías.
- Las fuentes estructuradas se determinaban por lista negra. Ahora es lista
  blanca: `attribute_global`, `attribute_local`, `wc_field` y `meta`.
- Cuando una regla pedía atributo o eje de variación y el dato estaba en el
  texto, el informe decía «no he encontrado este dato», que era falso y
  verificable. Ahora reconoce que está escrito y propone hacerlo seleccionable.

## [0.1.0-dev] — 2026-12-02

Primera versión. Cubre la mitad de atrás del bucle, sin ninguna llamada a IA.

### Añadido
- Esqueleto del plugin, comprobación de requisitos y declaración de
  compatibilidad con HPOS.
- Lectura del catálogo por lotes, reanudable, con tamaño de lote ajustado al
  límite de memoria del hosting.
- Normalización a documento canónico con hechos, fragmentos y ejes de variación.
  Los datos volátiles quedan deliberadamente fuera.
- Motor de auditoría heurística y siete packs de reglas por vertical.
- Panel con el ranking de carencias por impacto y las fichas peor documentadas.
- Detección de patrones de inyección de prompt en el contenido del catálogo.
- 69 pruebas del motor que se ejecutan sin WordPress.
