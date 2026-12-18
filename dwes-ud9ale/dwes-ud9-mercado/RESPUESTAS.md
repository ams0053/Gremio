# RESPUESTAS · UD9 Mercado del Gremio (RA 6)

## Declaración de uso de IA

He usado claude para ayudarme con los pasos a seguir en la actividad solo los paso  a paso

---

## Paso 1 · Conexión (CE b)

`Conexion::obtener()` construye el DSN `mysql:host=db;port=3306;dbname=mercado_gremio;charset=utf8mb4` a partir de `config.php` y abre **una sola** conexión por petición (singleton). Opciones: `ERRMODE_EXCEPTION`, `FETCH_ASSOC` y `EMULATE_PREPARES => false`.

![Paso 1](capturas/paso1_conexion.png)

---

## Paso 2 · Consultas con filtros (CE c, d)

![Poción ≤ 100](capturas/paso2_filtro_pocion_100.png)
![Solo con stock](capturas/paso2_solo_stock.png)
![Precio descendente](capturas/paso2_orden_precio_desc.png)
![Inyección en ORDER BY](capturas/paso2_inyeccion_orden.png)

- Tipo *Poción* + precio máximo 100 → **2 objetos** (Poción de curación y Poción de maná).
- *Solo con stock* → desaparece la *Brújula encantada*.
- *Precio ↓* → el primero es el *Elixir del fénix*.

**¿Por qué `?orden=nombre;DROP TABLE objetos` no hace nada?** Porque el valor de `orden` nunca se pega en el SQL: se usa solo como **clave** de la lista blanca `self::ORDENES`. Si no es una de las claves conocidas (`nombre`, `precio_asc`, `precio_desc`, `stock`), se usa `nombre ASC`. El texto del atacante no llega a MySQL. No se puede usar un parámetro (`?`) para el `ORDER BY` porque un marcador solo sustituye **valores**, no nombres de columna ni palabras clave como `ASC`/`DESC`; `ORDER BY ?` ordenaría por una constante de texto y no haría nada útil. Por eso la solución es la lista blanca.

---

## Paso 3 · Modos de fetch (CE c, e)

![Paso 3](capturas/paso3_fetch.png)

1. **Con `FETCH_NUM` la primera columna tiene índice 0.** El temario dice `$row[1]` para la primera columna y es **incorrecto**: `$row[1]` es la segunda. Los arrays de PHP empiezan en 0, así que la 1.ª columna es `$row[0]` y la 2.ª `$row[1]`.
2. Para rellenar un `<select>` con id y nombre usaría **`fetchAll(PDO::FETCH_KEY_PAIR)`**: con una consulta de dos columnas (`SELECT id, nombre ...`) devuelve directamente un array `[id => nombre]`, que se recorre con `foreach ($pares as $id => $nombre)` para pintar cada `<option value="$id">$nombre</option>`.

---

## Paso 4 · Alta, modificación y baja (CE f)

![Crear con etiquetas escapadas](capturas/paso4_crear_escapado.png)
![Nombre duplicado](capturas/paso4_duplicado.png)
![Sin cambios](capturas/paso4_sin_cambios.png)
![Borrado bloqueado por clave ajena](capturas/paso4_borrar_fk.png)
![Borrado correcto](capturas/paso4_borrar_ok.png)

- El objeto `Martillo <b>de</b> Thor` se ve **con las etiquetas como texto**, no en negrita. Lo consigue **`htmlspecialchars()`** (a través de la función `e()` del proyecto): convierte `<` en `&lt;`, `>` en `&gt;`, etc., y evita el XSS.
- Un nombre repetido → *"Ya existe un objeto con ese nombre"*: la columna `nombre` es `UNIQUE`, MySQL lanza el error **1062** y la página lo traduce.
- Editar sin cambiar nada → *"No había nada que cambiar"*: `rowCount()` devuelve **0**, porque MySQL cuenta solo las filas que realmente han cambiado.
- Borrar la *Espada corta de acero* no se deja: aparece en `compras` y `zurron` y la clave ajena (`ON DELETE RESTRICT`) lanza el error **1451**. El martillo recién creado sí se borra (`rowCount()` = 1).
- La descripción vacía se guarda como **NULL**; `crear()` devuelve el id con `lastInsertId()`.

---

## Paso 5 · Inyección SQL y login seguro (CE b, c)

![Ataque 1 al login inseguro](capturas/paso5_ataque_inseguro_usuario.png)
![Ataque 2 al login inseguro](capturas/paso5_ataque_inseguro_clave.png)
![El login seguro resiste](capturas/paso5_ataque_seguro_falla.png)
![Contraseña incorrecta](capturas/paso5_clave_incorrecta.png)
![Login correcto](capturas/paso5_login_ok.png)

**¿Por qué entra el login inseguro?** El SQL se construye pegando texto:

```sql
SELECT id, usuario FROM legado_usuarios WHERE usuario = '$usuario' AND password = '$clave'
```

- Con usuario `admin' -- ` queda `... WHERE usuario = 'admin' -- ' AND password = '...'`. La comilla cierra el texto y `-- ` (con el espacio) **comenta el resto de la línea**, así que desaparece la comprobación de la contraseña: entra como *admin* con cualquier clave.
- Con contraseña `' OR '1'='1` queda `... AND password = '' OR '1'='1'`. Como `'1'='1'` es siempre verdadero y `OR` tiene menos precedencia que `AND`, la condición se cumple para **todas** las filas y entra el primer usuario.

El problema es que el dato del usuario se interpreta como **parte del SQL** (código), no como un valor.

**Login seguro:** busca al usuario con una sentencia preparada (`WHERE usuario = ?`); el SQL y el dato viajan por separado, así que `admin' -- ` es solo un nombre de usuario que no existe. La contraseña se comprueba **en PHP** con `password_verify($clave, $hash)`, nunca en SQL, y el hash no sale del modelo (`unset($fila['password_hash'])`). Pruebas: `elira` / `gremio123` → *Bienvenido, Elira Vientoclaro*; `elira` / `otra` → *Usuario o contraseña incorrectos*; los dos ataques en el login seguro **no entran**.

---

## Paso 6 · La compra como transacción (CE g)

![1. Compra normal](capturas/paso6_1_compra_normal.png)
![2. Fallo simulado con transacción: ROLLBACK](capturas/paso6_2_rollback.png)
![3. Fallo simulado SIN transacción](capturas/paso6_3_sin_transaccion.png)
![4a. Sin stock](capturas/paso6_4_sin_stock.png)
![4b. Sin oro](capturas/paso6_4_sin_oro.png)

1. **Compra normal:** baja el oro, baja el stock, el objeto entra en el zurrón y aparece en *Últimas compras*.
2. **Simular fallo (con transacción):** el fallo salta tras cobrar el oro, se hace `ROLLBACK` y el oro **no cambia**; nada queda a medias. El `catch` relanza la excepción (`throw $ex`) para que la página se entere del fallo.
3. **Simular fallo + SIN transacción:** Lío **pierde el oro y no recibe nada**. Sin transacción cada `UPDATE` se confirma al instante (autocommit): el cobro ya es definitivo cuando salta el fallo y no se ha restado el stock, ni metido el objeto en el zurrón, ni registrado la compra. La base de datos queda **inconsistente**. Es justo lo que evita una transacción: las cuatro escrituras se hacen todas o ninguna (atomicidad).
4. **Reglas de negocio:** *Brújula encantada* (stock 0) → error de stock; *Elixir del fénix* con Lío (95 de oro, cuesta 1500) → error de oro. En ambos casos no se escribe nada.

`SELECT ... FOR UPDATE` bloquea las filas leídas hasta el `COMMIT`, de modo que si dos aventureros compran el último objeto a la vez, el segundo espera y ve el stock ya actualizado (evita vender dos veces la última unidad).

---

## Paso 7 · Importar un CSV (CE e, f)

![CSV con errores](capturas/paso7_csv_con_errores.png)
![CSV nuevo](capturas/paso7_csv_nuevo.png)
![Catálogo tras importar](capturas/paso7_catalogo_tras_importar.png)

- *Catálogo con errores* → *"No se ha importado nada (ROLLBACK). Línea 3: Tipo no válido. Línea 4: El precio debe ser un entero mayor que 0."*
- *Catálogo nuevo* → *"3 nuevos y 2 actualizados"*; la *Poción de curación* cuesta ahora **22**.
- La cabecera se limpia del BOM de Excel, cada línea se valida con `ObjetoModelo::validar()`, todo va en **una transacción** y el fichero se cierra siempre (`finally`). Con `INSERT ... ON DUPLICATE KEY UPDATE`, `rowCount()` vale 1 si inserta y 2 si actualiza una fila existente.

---

## Qué me ha costado más

- **`rowCount()` y `ON DUPLICATE KEY UPDATE`:** entender que `rowCount()` vale 0 si el `UPDATE` no cambia ningún dato, y que con el upsert vale 1 (fila nueva) o 2 (fila modificada), para contar bien insertados y actualizados.
- **Que el `ROLLBACK` no esconda el fallo:** el `catch` debe hacer `rollBack()` **y** relanzar la excepción; si no, la página dice "Compra realizada" aunque haya fallado.
- **`ORDER BY` no admite parámetros:** hay que usar una lista blanca en lugar de un marcador.
- **Numeración de líneas del CSV:** la cabecera es la línea 1, por eso la primera fila de datos es la 2 y los errores salen en las líneas 3 y 4.
