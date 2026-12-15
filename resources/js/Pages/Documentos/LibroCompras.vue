<script setup lang="ts">
import { ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Vacio from '@/Components/Vacio.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, numero, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Montos { exento: number; neto: number; iva: number; iva_no_recuperable: number; total: number }
interface Fila extends Montos { id: number; tipo: string; folio: number; fecha: string | null; rut: string | null; razon_social: string | null; estimado: boolean; en_rcv: boolean }
const props = defineProps<{ mes: string; filas: Fila[]; resumen: (Montos & { tipo: string; cantidad: number })[]; totales: Montos; estimados: number; fuera_de_rcv: number }>();
const puede = usePermisos();
const mes = ref(props.mes);
watch(mes, (m) => m && router.get('/documentos/libro-de-compras', { mes: m }, { preserveState: true, replace: true }));
const exportar = () => (window.location.href = `/documentos/libro-de-compras?mes=${props.mes}&exportar=1`);
</script>

<template>
    <Head title="Libro de compras" />
    <Encabezado titulo="Libro de compras" bajada="Documentos del período por fecha de recepción en el SII (o de emisión si aún no están en el RCV). Las notas de crédito restan. Excluye nulos, reclamados y guías.">
        <input v-model="mes" type="month" class="campo h-11 w-auto" aria-label="Período" />
        <button v-if="puede('documentos.libro-de-compras.exportar')" class="btn btn-secundario" @click="exportar"><Icono nombre="descargar" :tamano="18" /> Exportar</button>
    </Encabezado>

    <p v-if="estimados || fuera_de_rcv" class="mb-4 rounded bg-estado-alerta-bg p-3 text-[14px] text-estado-alerta">
        <span v-if="fuera_de_rcv">{{ numero(fuera_de_rcv) }} documentos no están en el RCV del SII. </span>
        <span v-if="estimados">{{ numero(estimados) }} tienen el IVA estimado desde la planilla: carga el RCV del mes para cuadrar con el SII.</span>
    </p>

    <div class="tarjeta mb-6 overflow-x-auto">
        <table class="tabla">
            <thead><tr><th>Tipo</th><th class="text-right">Documentos</th><th class="text-right">Exento</th><th class="text-right">Neto</th><th class="text-right">IVA recuperable</th><th class="text-right">IVA no recuperable</th><th class="text-right">Total</th></tr></thead>
            <tbody>
                <tr v-for="r in resumen" :key="r.tipo"><td>{{ r.tipo }}</td><td class="num text-right">{{ numero(r.cantidad) }}</td><td class="num text-right">{{ pesos(r.exento) }}</td><td class="num text-right">{{ pesos(r.neto) }}</td><td class="num text-right">{{ pesos(r.iva) }}</td><td class="num text-right">{{ pesos(r.iva_no_recuperable) }}</td><td class="num text-right font-semibold">{{ pesos(r.total) }}</td></tr>
            </tbody>
            <tfoot><tr class="font-semibold"><td>Total del período</td><td class="num text-right">{{ numero(filas.length) }}</td><td class="num text-right">{{ pesos(totales.exento) }}</td><td class="num text-right">{{ pesos(totales.neto) }}</td><td class="num text-right">{{ pesos(totales.iva) }}</td><td class="num text-right">{{ pesos(totales.iva_no_recuperable) }}</td><td class="num text-right">{{ pesos(totales.total) }}</td></tr></tfoot>
        </table>
    </div>

    <div class="tarjeta overflow-x-auto">
        <table v-if="filas.length" class="tabla">
            <thead><tr><th>Documento</th><th>Fecha</th><th>Proveedor</th><th class="text-right">Exento</th><th class="text-right">Neto</th><th class="text-right">IVA</th><th class="text-right">Total</th></tr></thead>
            <tbody>
                <tr v-for="f in filas" :key="f.id">
                    <td class="whitespace-nowrap"><Link :href="`/documentos/compras/${f.id}`" class="text-naranja-profundo">{{ f.tipo }} <span class="num font-semibold">N° {{ f.folio }}</span></Link></td>
                    <td class="num whitespace-nowrap">{{ fecha(f.fecha) }}</td>
                    <td><div>{{ f.razon_social }}</div><div class="num text-[13px] text-grafito">{{ f.rut ? rut(f.rut) : '' }}</div></td>
                    <td class="num text-right">{{ pesos(f.exento) }}</td>
                    <td class="num text-right">{{ pesos(f.neto) }}</td>
                    <td class="num text-right">{{ pesos(f.iva) }}<span v-if="f.estimado" class="text-[12px] text-grafito"> est.</span></td>
                    <td class="num text-right font-semibold">{{ pesos(f.total) }}</td>
                </tr>
            </tbody>
        </table>
        <Vacio v-else titulo="Sin documentos en el período" texto="Elige otro mes o carga el RCV." />
    </div>
</template>
