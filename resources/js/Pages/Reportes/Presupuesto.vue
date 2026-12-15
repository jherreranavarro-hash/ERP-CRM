<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Kpi from '@/Components/Kpi.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Fila {
    clave: string; cuenta_id: number; cuenta: string; tipo: string; centro_costo_id: number | null; centro: string; presupuesto: number; real: number; diferencia: number;
    porcentaje: number | null; desfavorable: boolean; presupuesto_id: number | null; montos: number[] | null;
}
const props = defineProps<{
    filas: Fila[];
    totales: { gasto: { presupuesto: number; real: number }; ingreso: { presupuesto: number; real: number } };
    filtros: { anio: number; mes: number; centro: number | null };
    cuentas: { id: number; codigo: string; nombre: string; tipo: string }[];
    centros: { id: number; codigo: string; nombre: string }[];
}>();
const puede = usePermisos();
const meses = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
const f = reactive({ ...props.filtros });
const consulta = () => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== null).map(([k, v]) => [k, String(v)]));
watch(f, () => router.get('/reportes/presupuesto', consulta(), { preserveState: true, replace: true }));
const exportar = computed(() => `/reportes/presupuesto?${new URLSearchParams({ ...consulta(), exportar: '1' })}`);

const abierto = ref(false);
const form = useForm({ anio: props.filtros.anio, cuenta_id: null as number | null, centro_costo_id: props.filtros.centro ?? (props.centros[0]?.id ?? null), montos: Array(12).fill(0) as number[] });
const anual = ref<number | null>(null);
const abrir = (x: Fila | null) => {
    form.clearErrors();
    form.anio = f.anio;
    form.cuenta_id = x?.cuenta_id ?? null;
    form.centro_costo_id = x?.centro_costo_id ?? f.centro ?? props.centros[0]?.id ?? null;
    form.montos = x?.montos ? [...x.montos] : Array(12).fill(0);
    anual.value = null;
    abierto.value = true;
};
const repartir = () => {
    const a = anual.value ?? 0;
    const base = Math.floor(a / 12);
    form.montos = Array.from({ length: 12 }, (_, i) => (i === 11 ? a - base * 11 : base));
};
const totalForm = computed(() => form.montos.reduce((s, m) => s + (Number(m) || 0), 0));
const guardar = () => form.post('/reportes/presupuesto', { preserveScroll: true, onSuccess: () => (abierto.value = false) });
const eliminar = (x: Fila) => x.presupuesto_id && confirm(`¿Eliminar el presupuesto de ${x.cuenta} en ${x.centro}?`) && router.delete(`/reportes/presupuesto/${x.presupuesto_id}`, { preserveScroll: true });
const de = (tipo: string) => props.filas.filter((x) => x.tipo === tipo);
</script>

<template>
    <Head title="Presupuesto vs. real" />
    <Encabezado titulo="Presupuesto vs. real" bajada="Presupuesto mensual por cuenta y centro de costo, comparado con lo contabilizado. Acumulado desde enero hasta el mes elegido.">
        <a v-if="puede('reportes.presupuesto.exportar')" :href="exportar" class="btn btn-secundario no-underline"><Icono nombre="descargar" :tamano="18" /> Exportar</a>
        <button v-if="puede('reportes.presupuesto.crear')" class="btn btn-primario" @click="abrir(null)"><Icono nombre="mas" :tamano="18" /> Agregar línea</button>
    </Encabezado>

    <div class="tarjeta mb-6 flex flex-wrap items-center gap-3 p-4">
        <input v-model.number="f.anio" type="number" min="2000" max="2100" class="campo num h-10 w-28" aria-label="Año" />
        <select v-model.number="f.mes" class="campo h-10 w-auto" aria-label="Hasta el mes"><option v-for="(m, i) in meses" :key="m" :value="i + 1">Hasta {{ m.toLowerCase() }}</option></select>
        <select v-model="f.centro" class="campo h-10 w-auto" aria-label="Centro de costo"><option :value="null">Todos los centros</option><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} · {{ c.nombre }}</option></select>
    </div>

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Gasto presupuestado" :valor="pesos(totales.gasto.presupuesto)" />
        <Kpi etiqueta="Gasto real" :valor="pesos(totales.gasto.real)" :tono="totales.gasto.real > totales.gasto.presupuesto ? 'error' : 'ok'" />
        <Kpi etiqueta="Ejecutado" :valor="totales.gasto.presupuesto ? `${Math.round((totales.gasto.real * 100) / totales.gasto.presupuesto)} %` : '—'" />
    </div>

    <div class="tarjeta overflow-x-auto">
        <table v-if="filas.length" class="tabla">
            <thead><tr><th>Cuenta</th><th>Centro</th><th class="text-right">Presupuesto</th><th class="text-right">Real</th><th class="text-right">Diferencia</th><th class="text-right">Ejecutado</th><th class="w-px"></th></tr></thead>
            <tbody>
                <template v-for="tipo in ['ingreso', 'gasto']" :key="tipo">
                    <tr v-if="de(tipo).length"><td colspan="7" class="bg-hormigon font-semibold">{{ tipo === 'ingreso' ? 'Ingresos' : 'Gastos' }}</td></tr>
                    <tr v-for="x in de(tipo)" :key="x.clave">
                        <td>{{ x.cuenta }}</td>
                        <td class="text-[14px]">{{ x.centro }}</td>
                        <td class="num whitespace-nowrap text-right">{{ pesos(x.presupuesto) }}</td>
                        <td class="num whitespace-nowrap text-right">{{ pesos(x.real) }}</td>
                        <td class="num whitespace-nowrap text-right" :class="x.diferencia ? (x.desfavorable ? 'font-semibold text-estado-error' : 'text-estado-ok') : ''">{{ pesos(x.diferencia) }}</td>
                        <td class="num text-right">{{ x.porcentaje === null ? 'Sin presupuesto' : `${x.porcentaje.toString().replace('.', ',')} %` }}</td>
                        <td class="whitespace-nowrap text-right">
                            <div class="flex justify-end gap-2">
                                <button v-if="x.centro_costo_id && puede('reportes.presupuesto.editar')" class="btn btn-secundario btn-sm" @click="abrir(x)">{{ x.presupuesto_id ? 'Editar' : 'Presupuestar' }}</button>
                                <button v-if="x.presupuesto_id && puede('reportes.presupuesto.eliminar')" class="btn btn-secundario btn-sm" @click="eliminar(x)">Eliminar</button>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <Vacio v-else titulo="Sin presupuesto ni movimientos" texto="Agrega líneas de presupuesto por cuenta y centro de costo." />
    </div>

    <Modal :abierto="abierto" titulo="Línea de presupuesto" ancho="lg" @cerrar="abierto = false">
        <form id="form-presupuesto" class="grid gap-5 sm:grid-cols-3" @submit.prevent="guardar">
            <Campo etiqueta="Cuenta" id="p-cuenta" :error="form.errors.cuenta_id" obligatorio class="sm:col-span-2">
                <select id="p-cuenta" v-model="form.cuenta_id" class="campo h-11"><option :value="null">Elige</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Año" id="p-anio" :error="form.errors.anio" obligatorio><input id="p-anio" v-model.number="form.anio" type="number" class="campo num h-11" /></Campo>
            <Campo etiqueta="Centro de costo" id="p-centro" :error="form.errors.centro_costo_id" obligatorio class="sm:col-span-2">
                <select id="p-centro" v-model="form.centro_costo_id" class="campo h-11"><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Repartir un monto anual" id="p-anual">
                <div class="flex gap-2"><input id="p-anual" v-model.number="anual" type="number" min="0" class="campo num h-11" /><button type="button" class="btn btn-secundario btn-sm" @click="repartir">Repartir</button></div>
            </Campo>
            <div class="grid grid-cols-3 gap-3 sm:col-span-3 sm:grid-cols-6">
                <label v-for="(m, i) in meses" :key="m" class="text-[13px] text-grafito">{{ m }}<input v-model.number="form.montos[i]" type="number" min="0" class="campo num h-10" :aria-label="`Monto ${m}`" /></label>
            </div>
            <p class="text-[15px] sm:col-span-3">Total del año: <strong class="num">{{ pesos(totalForm) }}</strong></p>
            <p v-if="form.errors.montos" class="text-[14px] text-estado-error sm:col-span-3">{{ form.errors.montos }}</p>
        </form>
        <template #pie>
            <button class="btn btn-secundario" @click="abierto = false">Cancelar</button>
            <button type="submit" form="form-presupuesto" class="btn btn-primario" :disabled="form.processing || !form.cuenta_id">Guardar</button>
        </template>
    </Modal>
</template>
