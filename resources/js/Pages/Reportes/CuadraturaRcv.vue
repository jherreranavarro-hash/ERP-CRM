<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Kpi from '@/Components/Kpi.vue';
import Vacio from '@/Components/Vacio.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Doc { id: number; tipo: string; folio: number; fecha: string | null; rut: string | null; razon_social: string | null; total: number; estado_imputacion: string }
const props = defineProps<{
    mes: string;
    resumen: { documentos: number; en_rcv: number; neto: number; iva_libro: number; total: number; iva_libro_contabilizado: number; iva_contable: number; diferencia_iva: number; iva_estimado: number };
    rcv_sin_contabilizar: Doc[];
    fuera_del_rcv: Doc[];
}>();
const puede = usePermisos();
const mes = ref(props.mes);
watch(mes, () => router.get('/reportes/cuadratura-rcv', { mes: mes.value }, { preserveState: true, replace: true }));
const exportar = computed(() => `/reportes/cuadratura-rcv?${new URLSearchParams({ mes: mes.value, exportar: '1' })}`);
const estados: Record<string, string> = { pendiente: 'Sin imputar', imputado: 'Por aprobar', aprobado: 'Contabilizado' };
const listas = computed(() => [
    { titulo: 'En el RCV y sin contabilizar', ayuda: 'El SII los registra como recibidos: impútalos para que el IVA crédito entre al mes.', docs: props.rcv_sin_contabilizar },
    { titulo: 'Fuera del RCV', ayuda: 'Vienen de la planilla, de un XML o se ingresaron a mano, y no están en el RCV cargado. Si el RCV del mes ya está completo, revísalos con el proveedor antes de usar su IVA.', docs: props.fuera_del_rcv },
]);
</script>

<template>
    <Head title="Cuadratura con el RCV" />
    <Encabezado titulo="Cuadratura con el RCV" bajada="Compara el libro de compras del mes (base RCV del SII) con lo contabilizado. Debe cuadrar antes de declarar el F29 y cerrar el mes.">
        <input v-model="mes" type="month" class="campo h-11 w-44" aria-label="Mes" />
        <a v-if="puede('reportes.cuadratura-rcv.exportar')" :href="exportar" class="btn btn-secundario no-underline"><Icono nombre="descargar" :tamano="18" /> Exportar</a>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-4">
        <Kpi etiqueta="Documentos del libro" :valor="`${resumen.documentos} (${resumen.en_rcv} en RCV)`" />
        <Kpi etiqueta="IVA del libro" :valor="pesos(resumen.iva_libro)" />
        <Kpi etiqueta="IVA crédito contabilizado" :valor="pesos(resumen.iva_contable)" />
        <Kpi etiqueta="Diferencia" :valor="pesos(resumen.diferencia_iva)" :tono="resumen.diferencia_iva ? 'naranja' : 'ok'" />
    </div>
    <p class="mb-6 text-[14px] text-grafito">
        La diferencia compara el IVA contabilizado en el mes con el IVA de los documentos del libro ya contabilizados ({{ pesos(resumen.iva_libro_contabilizado) }}).
        Suele venir de documentos contabilizados en otro mes que el de su recepción, o de asientos manuales a la cuenta de IVA crédito.
        <template v-if="resumen.iva_estimado"> {{ resumen.iva_estimado }} documentos tienen el IVA estimado en 19 % porque aún no están en el RCV.</template>
    </p>

    <div v-for="l in listas" :key="l.titulo" class="tarjeta mb-6">
        <div class="border-b border-linea px-4 py-3"><h3 class="font-semibold">{{ l.titulo }} <span class="num text-grafito">({{ l.docs.length }})</span></h3><p class="text-[14px] text-grafito">{{ l.ayuda }}</p></div>
        <div class="overflow-x-auto">
            <table v-if="l.docs.length" class="tabla">
                <thead><tr><th>Documento</th><th>Emisión</th><th>Proveedor</th><th class="text-right">Total</th><th>Imputación</th></tr></thead>
                <tbody>
                    <tr v-for="d in l.docs" :key="d.id">
                        <td><Link :href="`/documentos/compras/${d.id}`" class="text-naranja-profundo">{{ d.tipo }} N° {{ d.folio }}</Link></td>
                        <td class="num">{{ fecha(d.fecha) }}</td>
                        <td><div>{{ d.razon_social }}</div><div v-if="d.rut" class="num text-[13px] text-grafito">{{ rut(d.rut) }}</div></td>
                        <td class="num whitespace-nowrap text-right">{{ pesos(d.total) }}</td>
                        <td>{{ estados[d.estado_imputacion] ?? d.estado_imputacion }}</td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else titulo="Nada aquí" texto="Este punto cuadra." />
        </div>
    </div>
</template>
