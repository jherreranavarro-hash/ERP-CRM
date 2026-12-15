<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import type { Paginado } from '@/types';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Paginacion from '@/Components/Paginacion.vue';
import Vacio from '@/Components/Vacio.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, numero, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Fila {
    id: number; rut: string | null; razon_social: string | null; tipo: string; folio: number; fecha_emision: string | null;
    monto_total: number; costo: number; montos_estimados: boolean; categoria: string | null; motivo_rechazo: string | null;
    imputador: string | null; imputado_por_mi: boolean; reparto: { cuenta: string; centro: string | null; monto: number }[]; sugerido: boolean;
}
const props = defineProps<{
    documentos: Paginado<Fila>;
    conteo: { pendiente: number; imputado: number; aprobado: number };
    vista: 'pendiente' | 'imputado' | 'aprobado';
    filtros: { buscar?: string; categoria?: string; mes?: string };
    categorias: string[];
    umbral: number;
}>();
const puede = usePermisos();

const f = reactive({ buscar: props.filtros.buscar ?? '', categoria: props.filtros.categoria ?? '', mes: props.filtros.mes ?? '' });
const ir = (vista: string) => router.get('/documentos/por-imputar', Object.fromEntries(Object.entries({ ...f, vista }).filter(([, v]) => v !== '')), { preserveState: true, replace: true });
let t: ReturnType<typeof setTimeout>;
watch(f, () => { clearTimeout(t); t = setTimeout(() => ir(props.vista), 300); });

const elegidos = ref<number[]>([]);
const conSugerencia = computed(() => props.documentos.data.filter((d) => d.sugerido).map((d) => d.id));
const todos = computed({
    get: () => conSugerencia.value.length > 0 && conSugerencia.value.every((id) => elegidos.value.includes(id)),
    set: (v: boolean) => (elegidos.value = v ? [...conSugerencia.value] : []),
});
function imputarElegidos() {
    router.post('/documentos/por-imputar/masivo', { ids: elegidos.value }, { preserveScroll: true, onSuccess: () => (elegidos.value = []) });
}
const aprobar = (id: number) => router.post(`/documentos/compras/${id}/aprobar`, {}, { preserveScroll: true });

const pestanas = [
    { clave: 'pendiente', nombre: 'Por imputar' },
    { clave: 'imputado', nombre: 'Por aprobar' },
    { clave: 'aprobado', nombre: 'Contabilizados' },
] as const;
</script>

<template>
    <Head title="Bandeja por imputar" />
    <Encabezado titulo="Bandeja por imputar" :bajada="`Reparte cada documento entre cuentas y centros de costo. Hasta ${pesos(umbral)} se contabiliza al imputar; sobre ese monto, otra persona aprueba.`" />

    <div class="mb-4 flex flex-wrap gap-2" role="tablist">
        <button v-for="p in pestanas" :key="p.clave" role="tab" :aria-selected="vista === p.clave" class="btn" :class="vista === p.clave ? 'btn-primario' : 'btn-secundario'" @click="ir(p.clave)">
            {{ p.nombre }} <span class="num ml-1 opacity-80">{{ numero(conteo[p.clave]) }}</span>
        </button>
    </div>

    <div class="tarjeta">
        <div class="grid gap-3 border-b border-linea p-4 md:grid-cols-4">
            <div class="relative md:col-span-2">
                <Icono nombre="buscar" :tamano="18" class="absolute left-3 top-1/2 -translate-y-1/2 text-grafito" />
                <input v-model="f.buscar" class="campo h-11 pl-10" placeholder="Proveedor, RUT o folio" aria-label="Buscar" />
            </div>
            <select v-model="f.categoria" class="campo h-11" aria-label="Categoría"><option value="">Todas las categorías</option><option v-for="c in categorias" :key="c" :value="c">{{ c }}</option></select>
            <input v-model="f.mes" type="month" class="campo h-11" aria-label="Mes de emisión" />
        </div>

        <div v-if="vista === 'pendiente' && puede('documentos.por-imputar.editar') && conSugerencia.length" class="flex flex-wrap items-center gap-3 border-b border-linea bg-hormigon p-4">
            <label class="flex items-center gap-2 text-[15px]"><input v-model="todos" type="checkbox" class="h-5 w-5 accent-naranja" /> Elegir los {{ conSugerencia.length }} con sugerencia de esta página</label>
            <button class="btn btn-primario ml-auto" :disabled="!elegidos.length" @click="imputarElegidos">Imputar {{ elegidos.length || '' }} con la sugerencia</button>
        </div>

        <div class="overflow-x-auto">
            <table v-if="documentos.data.length" class="tabla">
                <thead><tr><th v-if="vista === 'pendiente'" class="w-px"></th><th>Emisión</th><th>Proveedor</th><th>Documento</th><th class="text-right">A imputar</th><th>{{ vista === 'pendiente' ? 'Sugerencia' : 'Reparto' }}</th><th class="w-px"></th></tr></thead>
                <tbody>
                    <tr v-for="d in documentos.data" :key="d.id">
                        <td v-if="vista === 'pendiente'"><input v-if="d.sugerido" v-model="elegidos" :value="d.id" type="checkbox" class="h-5 w-5 accent-naranja" :aria-label="`Elegir ${d.tipo} ${d.folio}`" /></td>
                        <td class="num whitespace-nowrap">{{ fecha(d.fecha_emision) }}</td>
                        <td><div>{{ d.razon_social }}</div><div class="num text-[13px] text-grafito">{{ d.rut ? rut(d.rut) : '' }}</div></td>
                        <td class="whitespace-nowrap"><div>{{ d.tipo }} <span class="num font-semibold">N° {{ d.folio }}</span></div><div v-if="d.categoria" class="text-[13px] text-grafito">{{ d.categoria }}</div></td>
                        <td class="num whitespace-nowrap text-right">
                            <div class="font-semibold">{{ pesos(d.costo) }}</div>
                            <div class="text-[13px] text-grafito">Total {{ pesos(d.monto_total) }}<span v-if="d.montos_estimados"> · IVA estimado</span></div>
                        </td>
                        <td>
                            <div v-for="(l, i) in d.reparto" :key="i" class="text-[14px]">{{ l.cuenta }}<span v-if="l.centro" class="num text-grafito"> · {{ l.centro }}</span><span v-if="d.reparto.length > 1" class="num text-grafito"> · {{ pesos(l.monto) }}</span></div>
                            <Chip v-if="!d.reparto.length" chico tono="error">Sin sugerencia</Chip>
                            <p v-if="d.motivo_rechazo" class="text-[13px] text-estado-error">Rechazado: {{ d.motivo_rechazo }}</p>
                            <p v-if="vista === 'imputado' && d.imputador" class="text-[13px] text-grafito">Imputó {{ d.imputador }}</p>
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <div class="flex justify-end gap-2">
                                <button v-if="vista === 'imputado' && puede('documentos.por-imputar.aprobar') && !d.imputado_por_mi" class="btn btn-primario btn-sm" @click="aprobar(d.id)">Aprobar</button>
                                <Link :href="`/documentos/compras/${d.id}`" class="btn btn-secundario btn-sm">{{ vista === 'pendiente' ? 'Imputar' : 'Ver' }}</Link>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else :titulo="vista === 'pendiente' ? 'Nada por imputar' : vista === 'imputado' ? 'Nada por aprobar' : 'Sin documentos contabilizados'" texto="Ajusta los filtros o carga documentos en el registro de compras." />
        </div>
        <Paginacion :datos="documentos" nombre="documentos" />
    </div>
</template>
