<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\PurchaseBook;
use App\Models\PurchaseBookEntry;
use Illuminate\Pagination\LengthAwarePaginator;

interface PurchaseBookContract
{
    /**
     * Obtiene el listado paginado de libros de compras con filtros.
     */
    public function getBooks(array $filters = [], int $perPage = 15): LengthAwarePaginator;

    /**
     * Obtiene o genera el libro de compras para un período específico.
     */
    public function findOrCreateBook(int $year, int $month, ?int $fortnight = null): PurchaseBook;

    /**
     * Obtiene un libro por ID con sus entradas.
     */
    public function getBookById(int $id, bool $reorder = true): PurchaseBook;

    /**
     * Sincroniza las transacciones (facturas y retenciones) en un libro abierto.
     */
    public function syncTransactions(PurchaseBook $book): PurchaseBook;

    /**
     * Actualiza una fila de transacción específica del libro.
     */
    public function updateEntry(PurchaseBook $book, int $entryId, array $data): PurchaseBookEntry;

    /**
     * Agrega una entrada manual a un libro abierto.
     */
    public function storeEntry(PurchaseBook $book, array $data): PurchaseBookEntry;

    /**
     * Elimina una entrada de un libro abierto.
     * Opcionalmente elimina también la factura asociada de la base del sistema si $deleteInvoiceFromSystem es true.
     */
    public function deleteEntry(PurchaseBook $book, int $entryId, bool $deleteInvoiceFromSystem = false): bool;

    /**
     * Cierra el libro de compras bloqueando su edición.
     */
    public function closeBook(PurchaseBook $book, int $userId): PurchaseBook;

    /**
     * Elimina un libro de compras abierto y sus entradas asociadas.
     */
    public function deleteBook(PurchaseBook $book): bool;

    /**
     * Recalcula los totales y el cuadro resumen de un libro.
     */
    public function recalculateTotals(PurchaseBook $book): void;

    /**
     * Reordena cronológicamente todas las operaciones del libro y reasigna números correlativos continuos.
     */
    public function reorderOperations(PurchaseBook $book): void;

    /**
     * Busca facturas por número o número de control para facilitar su incorporación manual.
     */
    public function searchInvoices(string $term): \Illuminate\Support\Collection;
}
