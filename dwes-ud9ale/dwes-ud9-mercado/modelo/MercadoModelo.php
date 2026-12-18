<?php
declare(strict_types=1);

/**
 * Operaciones del mercado que tocan varias tablas a la vez:
 * compras (transacción), estadísticas e importación/exportación CSV.
 */
final class MercadoModelo
{
    /** Pasos ejecutados en la última compra, para enseñarlos en pantalla. */
    public array $traza = [];

    public function __construct(private PDO $pdo) {}

    /**
     * Un aventurero compra $cantidad unidades de un objeto.
     *
     * Son CUATRO escrituras que tienen que ocurrir todas o ninguna:
     *   1. restar el oro al aventurero
     *   2. restar el stock al objeto
     *   3. meter el objeto en su zurrón
     *   4. registrar la compra
     *
     * @param bool $conTransaccion false = versión SIN transacción (para ver el problema)
     * @param bool $forzarFallo    true  = simula un fallo justo después de cobrar el oro
     * @throws DomainException si no hay oro o stock suficiente
     * @throws PDOException     si falla la base de datos
     */
    public function comprar(int $aventureroId, int $objetoId, int $cantidad, bool $conTransaccion = true, bool $forzarFallo = false): void
    {
        $this->traza = [];
        if ($cantidad < 1) {
            throw new DomainException('La cantidad debe ser al menos 1.');
        }

        try {
            // a) Abrir la transacción (o avisar de que no la hay)
            if ($conTransaccion) {
                $this->pdo->beginTransaction();
                $this->traza[] = 'BEGIN: empieza la transacción (nada es definitivo hasta el COMMIT).';
            } else {
                $this->traza[] = 'SIN transacción: cada UPDATE/INSERT se confirma al instante (autocommit).';
            }
            // FOR UPDATE bloquea las filas leídas hasta el commit: dos compras
            // simultáneas del último objeto no pueden leer el mismo stock.
            $bloqueo = $conTransaccion ? ' FOR UPDATE' : '';

            // b) Leer el oro del aventurero y el precio y stock del objeto
            $stmt = $this->pdo->prepare('SELECT nombre, oro FROM aventureros WHERE id = ?' . $bloqueo);
            $stmt->execute([$aventureroId]);
            $aventurero = $stmt->fetch();
            if ($aventurero === false) {
                throw new DomainException('El aventurero no existe.');
            }

            $stmt = $this->pdo->prepare('SELECT nombre, precio, stock FROM objetos WHERE id = ?' . $bloqueo);
            $stmt->execute([$objetoId]);
            $objeto = $stmt->fetch();
            if ($objeto === false) {
                throw new DomainException('El objeto no existe.');
            }
            $total = (int) $objeto['precio'] * $cantidad;
            $this->traza[] = "SELECT{$bloqueo}: {$aventurero['nombre']} tiene {$aventurero['oro']} de oro; "
                . "{$objeto['nombre']} cuesta {$objeto['precio']} y quedan {$objeto['stock']}.";

            // c) Reglas de negocio
            if ((int) $objeto['stock'] < $cantidad) {
                throw new DomainException("No hay stock suficiente de «{$objeto['nombre']}»: quedan {$objeto['stock']} y pides $cantidad.");
            }
            if ((int) $aventurero['oro'] < $total) {
                throw new DomainException("Oro insuficiente: {$aventurero['nombre']} tiene {$aventurero['oro']} y la compra cuesta $total.");
            }

            // d) Cobrar
            $stmt = $this->pdo->prepare('UPDATE aventureros SET oro = oro - :total WHERE id = :id');
            $stmt->execute([':total' => $total, ':id' => $aventureroId]);
            $this->traza[] = "UPDATE aventureros: restados $total de oro.";

            // e) Fallo simulado justo después de cobrar
            if ($forzarFallo) {
                throw new RuntimeException('Fallo simulado tras cobrar');
            }

            // f) Restar stock
            $stmt = $this->pdo->prepare('UPDATE objetos SET stock = stock - :cantidad WHERE id = :id');
            $stmt->execute([':cantidad' => $cantidad, ':id' => $objetoId]);
            $this->traza[] = "UPDATE objetos: restadas $cantidad unidades de stock.";

            // g) Meter en el zurrón (si ya lo tenía, suma la cantidad)
            $stmt = $this->pdo->prepare(
                'INSERT INTO zurron (aventurero_id, objeto_id, cantidad)
                 VALUES (:a, :o, :c) AS nuevo
                 ON DUPLICATE KEY UPDATE cantidad = zurron.cantidad + nuevo.cantidad'
            );
            $stmt->execute([':a' => $aventureroId, ':o' => $objetoId, ':c' => $cantidad]);
            $this->traza[] = 'INSERT zurron: el objeto entra en el zurrón.';

            // h) Registrar la compra con el precio de este momento
            $stmt = $this->pdo->prepare(
                'INSERT INTO compras (aventurero_id, objeto_id, cantidad, precio_unitario)
                 VALUES (:a, :o, :c, :p)'
            );
            $stmt->execute([':a' => $aventureroId, ':o' => $objetoId, ':c' => $cantidad, ':p' => $objeto['precio']]);
            $this->traza[] = 'INSERT compras: compra registrada.';

            // i) Confirmar todo a la vez
            if ($conTransaccion) {
                $this->pdo->commit();
                $this->traza[] = 'COMMIT: las cuatro escrituras se han guardado juntas.';
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
                $this->traza[] = 'ROLLBACK: se deshace todo lo hecho desde el BEGIN (' . $ex->getMessage() . ').';
            } else {
                $this->traza[] = 'ERROR (' . $ex->getMessage() . '). No había transacción: lo ya escrito NO se puede deshacer.';
            }
            throw $ex;   // la página tiene que enterarse del fallo
        }
    }

    /** Oro gastado por cada aventurero (LEFT JOIN para incluir a quien no ha comprado). */
    public function oroGastadoPorAventurero(): array
    {
        return $this->pdo->query(
            'SELECT a.nombre, COALESCE(SUM(c.cantidad * c.precio_unitario), 0) AS gastado
               FROM aventureros a
          LEFT JOIN compras c ON c.aventurero_id = a.id
              WHERE a.usuario <> \'admin\'
           GROUP BY a.id, a.nombre
           ORDER BY gastado DESC'
        )->fetchAll();
    }

    public function ultimasCompras(int $limite = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.fecha, a.nombre AS aventurero, o.nombre AS objeto,
                    c.cantidad, c.precio_unitario, c.cantidad * c.precio_unitario AS total
               FROM compras c
               JOIN aventureros a ON a.id = c.aventurero_id
               JOIN objetos o     ON o.id = c.objeto_id
           ORDER BY c.fecha DESC, c.id DESC
              LIMIT :limite'
        );
        // LIMIT necesita un entero: con bindValue + PARAM_INT funciona tenga o no
        // activada la emulación de sentencias preparadas
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Importa (o actualiza) objetos desde un CSV separado por ';'
     * Cabecera esperada: nombre;tipo;rareza;precio;stock;descripcion
     *
     * Todo el fichero va en UNA transacción: si una línea es incorrecta,
     * no se importa ninguna.
     *
     * @return array{insertados:int, actualizados:int, errores:list<string>}
     */
    public function importarCsv(string $ruta): array
    {
        $resultado = ['insertados' => 0, 'actualizados' => 0, 'errores' => []];
        $esperada  = ['nombre', 'tipo', 'rareza', 'precio', 'stock', 'descripcion'];

        // 7.1 · Abrir en modo lectura
        $f = @fopen($ruta, 'r');
        if ($f === false) {
            throw new RuntimeException('No se ha podido abrir el fichero CSV.');
        }

        try {
            // 7.2 · Cabecera, sin el BOM que añade Excel al guardar en UTF-8
            $cabecera = fgetcsv($f, null, ';', '"', '');
            if ($cabecera === false || $cabecera === [null]) {
                throw new DomainException('El fichero CSV está vacío.');
            }
            $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cabecera[0]);
            $cabecera = array_map(fn($c) => trim((string) $c), $cabecera);
            if ($cabecera !== $esperada) {
                throw new DomainException('Cabecera incorrecta. Se esperaba: ' . implode(';', $esperada));
            }

            // 7.3 · Se prepara UNA vez y se ejecuta una vez por línea
            $stmt = $this->pdo->prepare(
                'INSERT INTO objetos (nombre, tipo, rareza, precio, stock, descripcion)
                 VALUES (:nombre, :tipo, :rareza, :precio, :stock, :descripcion) AS n
                 ON DUPLICATE KEY UPDATE tipo = n.tipo, rareza = n.rareza, precio = n.precio,
                                         stock = n.stock, descripcion = n.descripcion'
            );

            // 7.4 · Todo el fichero en una transacción
            $this->pdo->beginTransaction();
            $linea = 1;                                   // la cabecera es la línea 1
            while (($campos = fgetcsv($f, null, ';', '"', '')) !== false) {
                $linea++;
                if ($campos === [null]) {                 // línea en blanco
                    continue;
                }
                if (count($campos) !== count($esperada)) {
                    $resultado['errores'][] = "Línea $linea: se esperaban " . count($esperada) . ' columnas y hay ' . count($campos) . '.';
                    continue;
                }
                // Excel en Windows puede guardar en ANSI: se convierte a UTF-8 si hace falta
                $campos = array_map(
                    fn($c) => mb_check_encoding((string) $c, 'UTF-8') ? (string) $c : mb_convert_encoding((string) $c, 'UTF-8', 'Windows-1252'),
                    $campos
                );

                [$d, $errores] = ObjetoModelo::validar(array_combine($esperada, $campos));
                if ($errores) {
                    $resultado['errores'][] = "Línea $linea: " . implode(' ', $errores);
                    continue;
                }

                $stmt->execute([
                    ':nombre'      => $d['nombre'],
                    ':tipo'        => $d['tipo'],
                    ':rareza'      => $d['rareza'],
                    ':precio'      => $d['precio'],
                    ':stock'       => $d['stock'],
                    ':descripcion' => $d['descripcion'] === '' ? null : $d['descripcion'],
                ]);
                // ON DUPLICATE KEY UPDATE: rowCount() = 1 fila nueva, 2 fila existente modificada
                // (0 si ya existía con los mismos datos: no cuenta como actualizada)
                match ($stmt->rowCount()) {
                    1       => $resultado['insertados']++,
                    2       => $resultado['actualizados']++,
                    default => null,
                };
            }

            // 7.5 · Una sola línea mala y no se importa nada
            if ($resultado['errores']) {
                $this->pdo->rollBack();
                $resultado['insertados'] = 0;
                $resultado['actualizados'] = 0;
            } else {
                $this->pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        } finally {
            fclose($f);
        }
        return $resultado;
    }
}
