<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Kpi from '@/Components/Kpi.vue';
import Vacio from '@/Components/Vacio.vue';
import Icono from '@/Components/Icono.vue';
import { pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Columna { id: number | null; codigo: string; nombre: string }
interface Fila { cuenta_id: number; codigo: string; nombre: string; tipo: string; celdas: Record<string, number>; total: number }
type Totales = Record<string, { ingresos: number; gastos: number; resultado: number }>;
const props = defineProps<{ columnas: Columna[]; filas: Fila[]; totales: Totales; filtros: { desde: string; hasta: string; unidad: number | null }; unidades: { id: number; codigo: string; nombre: string }[] }>();
const puede = usePermisos();
const f = reactive({ ...props.filtros });
const consulta = () => Object.fromEntries(Object.entries({ desde: f.desde, hasta: f.hasta, unidad: f.unidad ?? '' }).filter(([, v]) => v !== '').map(([k, v]) => [k, String(v)]));
watch(f, () => router.get('/reportes/resultado-por-unidad', consulta(), { preserveState: true, replace: true }));
const exportar = computed(() => `/reportes/resultado-por-unidad?${new URLSearchParams({ ...consulta(), exportar: '1' })}`);
const clave = (c: Columna) => String(c.id ?? 0);
const de = (tipo: string) => props.filas.filter((x) => x.tipo === tipo);
const total = computed(() => props.totales.total ?? { ingresos: 0, gastos: 0, resultado: 0 });
const abrir = (c: Columna) => { if (!f.unidad && c.id) f.unidad = c.id; };
</script>

<template>
    <Head title="Resultado por unidad" />
    <Encabezado titulo="Resultado por unidad de negocio" bajada="Ingresos y gastos del período por unidad, desde los asientos. Elige una unidad (o haz clic en su columna) para verla por centro de costo.">
        <a v-if="puede('reportes.resultado-por-unidad.exportar')" :href="exportar" class="btn btn-secundario no-underline"><Icono nombre="descargar" :tamano="18" /> Exportar</a>
    </Encabezado>

    <div class="tarjeta mb-6 flex flex-wrap items-center gap-3 p-4">
        <select v-model="f.unidad" class="campo h-10 w-auto" aria-label="Unidad de negocio"><option :value="null">Todas las unidades</option><option v-for="u in unidades" :key="u.id" :value="u.id">{{ u.codigo }} · {{ u.nombre }}</option></select>
        <div class="flex items-center gap-2 sm:ml-auto">
            <input v-model="f.desde" type="date" class="campo h-10 w-40" aria-label="Desde" />
            <span class="text-grafito">a</span>
            <input v-model="f.hasta" type="date" class="campo h-10 w-40" aria-label="Hasta" />
        </div>
    </div>

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Ingresos" :valor="pesos(total.ingresos)" />
        <Kpi etiqueta="Gastos" :valor="pesos(total.gastos)" />
        <Kpi etiqueta="Resultado" :valor="pesos(total.resultado)" :tono="total.resultado < 0 ? 'error' : 'ok'" />
    </div>

    <div class="tarjeta overflow-x-auto">
        <table v-if="filas.length" class="tabla">
            <thead>
                <tr>
                    <th>Cuenta</th>
                    <th v-for="c in columnas" :key="clave(c)" class="text-right">
                        <button v-if="!filtros.unidad && c.id" class="font-semibold text-naranja-profundo" :title="c.nombre" @click="abrir(c)">{{ c.codigo }}</button>
                        <span v-else :title="c.nombre">{{ c.codigo }}</span>
                    </th>
                    <th class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                <template v-for="tipo in ['ingreso', 'gasto']" :key="tipo">
                    <tr v-if="de(tipo).length"><td :colspan="columnas.length + 2" class="bg-hormigon font-semibold">{{ tipo === 'ingreso' ? 'Ingresos' : 'Gastos' }}</td></tr>
                    <tr v-for="x in de(tipo)" :key="x.cuenta_id">
                        <td><span class="num text-grafito">{{ x.codigo }}</span> {{ x.nombre }}</td>
                        <td v-for="c in columnas" :key="clave(c)" class="num whitespace-nowrap text-right">{{ x.celdas[clave(c)] ? pesos(x.celdas[clave(c)]) : '' }}</td>
                        <td class="num whitespace-nowrap text-right font-semibold">{{ pesos(x.total) }}</td>
                    </tr>
                </template>
            </tbody>
            <tfoot>
                <tr>
                    <td class="font-semibold">Resultado</td>
                    <td v-for="c in columnas" :key="clave(c)" class="num whitespace-nowrap text-right font-semibold" :class="(totales[clave(c)]?.resultado ?? 0) < 0 && 'text-estado-error'">{{ pesos(totales[clave(c)]?.resultado) }}</td>
                    <td class="num whitespace-nowrap text-right font-semibold" :class="total.resultado < 0 && 'text-estado-error'">{{ pesos(total.resultado) }}</td>
                </tr>
            </tfoot>
        </table>
        <Vacio v-else titulo="Sin movimientos" texto="No hay ingresos ni gastos contabilizados en el período." />
    </div>
</template>
