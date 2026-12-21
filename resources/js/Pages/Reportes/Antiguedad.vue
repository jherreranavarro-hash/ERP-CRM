<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Kpi from '@/Components/Kpi.vue';
import Vacio from '@/Components/Vacio.vue';
import Icono from '@/Components/Icono.vue';
import { pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

type Fila = { tercero_id: number; rut: string | null; nombre: string | null; documentos: number; total: number } & Record<string, number | string | null>;
const props = defineProps<{ filas: Fila[]; totales: Record<string, number>; tramos: Record<string, string>; corte: string }>();
const puede = usePermisos();
const corte = ref(props.corte);
watch(corte, () => router.get('/reportes/antiguedad-de-deuda', { corte: corte.value }, { preserveState: true, replace: true }));
const buscar = ref('');
const visibles = computed(() => {
    const q = buscar.value.trim().toLowerCase();
    return q ? props.filas.filter((f) => `${f.nombre} ${f.rut}`.toLowerCase().includes(q)) : props.filas;
});
const vencido = computed(() => props.totales.total - (props.totales.por_vencer ?? 0));
const exportar = computed(() => `/reportes/antiguedad-de-deuda?${new URLSearchParams({ corte: corte.value, exportar: '1' })}`);
</script>

<template>
    <Head title="Antigüedad de deuda" />
    <Encabezado titulo="Antigüedad de deuda" bajada="Lo que se debe a proveedores y prestadores (facturas, notas y líquidos de honorarios sin pagar), por días desde el vencimiento.">
        <input v-model="corte" type="date" class="campo h-11 w-44" aria-label="Fecha de corte" title="Fecha de corte" />
        <a v-if="puede('reportes.antiguedad-de-deuda.exportar')" :href="exportar" class="btn btn-secundario no-underline"><Icono nombre="descargar" :tamano="18" /> Exportar</a>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Deuda total" :valor="pesos(totales.total)" />
        <Kpi etiqueta="Vencida" :valor="pesos(vencido)" :tono="vencido > 0 ? 'naranja' : 'ok'" />
        <Kpi etiqueta="Más de 90 días" :valor="pesos(totales.d91)" :tono="totales.d91 > 0 ? 'error' : 'ok'" />
    </div>

    <div class="tarjeta">
        <div class="border-b border-linea p-4">
            <div class="relative max-w-md">
                <Icono nombre="buscar" :tamano="18" class="absolute left-3 top-1/2 -translate-y-1/2 text-grafito" />
                <input v-model="buscar" class="campo h-11 pl-10" placeholder="Acreedor o RUT" aria-label="Buscar" />
            </div>
        </div>
        <div class="overflow-x-auto">
            <table v-if="visibles.length" class="tabla">
                <thead><tr><th>Acreedor</th><th class="text-right">Docs.</th><th v-for="(n, k) in tramos" :key="k" class="text-right">{{ n }}</th><th class="text-right">Total</th></tr></thead>
                <tbody>
                    <tr v-for="x in visibles" :key="x.tercero_id">
                        <td><div>{{ x.nombre }}</div><div v-if="x.rut" class="num text-[13px] text-grafito">{{ rut(x.rut) }}</div></td>
                        <td class="num text-right">{{ x.documentos }}</td>
                        <td v-for="(n, k) in tramos" :key="k" class="num whitespace-nowrap text-right" :class="k === 'd91' && Number(x[k]) > 0 && 'font-semibold text-estado-error'">{{ x[k] ? pesos(Number(x[k])) : '' }}</td>
                        <td class="num whitespace-nowrap text-right font-semibold">{{ pesos(x.total) }}</td>
                    </tr>
                </tbody>
                <tfoot><tr><td class="font-semibold">Total</td><td></td><td v-for="(n, k) in tramos" :key="k" class="num whitespace-nowrap text-right font-semibold">{{ pesos(totales[k]) }}</td><td class="num whitespace-nowrap text-right font-semibold">{{ pesos(totales.total) }}</td></tr></tfoot>
            </table>
            <Vacio v-else titulo="Sin deuda" texto="No hay documentos pendientes de pago a la fecha de corte." />
        </div>
    </div>
</template>
