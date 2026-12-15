<script setup lang="ts">
import { reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import type { Paginado } from '@/types';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Kpi from '@/Components/Kpi.vue';
import Paginacion from '@/Components/Paginacion.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, numero, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Documento {
    id: number; rut: string | null; razon_social: string | null; tipo: string; es_nota_credito: boolean; folio: number;
    fecha_emision: string | null; fecha_vencimiento: string | null; monto: number; estado_pago: string; medio_pago: string | null;
    nomina: number | null; categoria: string | null; tipo_servicio: string | null; cuenta: string | null; centro: string | null; observacion: string | null;
}
type Filtros = { buscar?: string; estado?: string; categoria?: string; tipo?: string; desde?: string; hasta?: string; sin_imputar?: string };
const props = defineProps<{
    documentos: Paginado<Documento>;
    resumen: { adeudado: number; en_nomina: number; pagado: number; por_revisar: number; sin_imputar: number };
    filtros: Filtros;
    estados: Record<string, string>;
    tipos: Record<string, string>;
    categorias: string[];
    centros: { id: number; codigo: string; nombre: string }[];
}>();
const puede = usePermisos();

const f = reactive({
    buscar: props.filtros.buscar ?? '', estado: props.filtros.estado ?? '', categoria: props.filtros.categoria ?? '', tipo: props.filtros.tipo ?? '',
    desde: props.filtros.desde ?? '', hasta: props.filtros.hasta ?? '', sin_imputar: props.filtros.sin_imputar === '1' || props.filtros.sin_imputar === 'true',
});
const consulta = () => Object.fromEntries(Object.entries({ ...f, sin_imputar: f.sin_imputar ? '1' : '' }).filter(([, v]) => v !== ''));
let t: ReturnType<typeof setTimeout>;
watch(f, () => { clearTimeout(t); t = setTimeout(() => router.get('/documentos/registro-de-compras', consulta(), { preserveState: true, replace: true }), 300); });

const tono: Record<string, 'neutro' | 'alerta' | 'info' | 'ok' | 'error' | 'naranja'> = {
    pendiente: 'alerta', en_nomina: 'info', pagado: 'ok', neteado: 'ok', nulo: 'neutro', revisar: 'naranja',
};

const cargando = ref(false);
const tipoCarga = ref<'rcv' | 'xml' | 'planilla'>('rcv');
const carga = useForm<{ archivo: File | null; archivos: File[]; centro_costo_id: number | null }>({ archivo: null, archivos: [], centro_costo_id: null });
const listo = () => (tipoCarga.value === 'xml' ? carga.archivos.length > 0 : !!carga.archivo);
function importar() {
    const ruta = { rcv: 'rcv', xml: 'xml', planilla: 'importar' }[tipoCarga.value];
    carga.transform((datos) => (tipoCarga.value === 'xml' ? { archivos: datos.archivos } : tipoCarga.value === 'rcv' ? { archivo: datos.archivo } : { archivo: datos.archivo, centro_costo_id: datos.centro_costo_id }))
        .post(`/documentos/registro-de-compras/${ruta}`, { forceFormData: true, preserveScroll: true, onSuccess: () => { cargando.value = false; carga.reset(); } });
}
const exportar = () => (window.location.href = `/documentos/registro-de-compras?${new URLSearchParams({ ...consulta(), exportar: '1' })}`);
</script>

<template>
    <Head title="Registro de compras" />
    <Encabezado titulo="Registro de compras" bajada="Documentos recibidos de proveedores, con su estado de pago y la imputación sugerida. Se cargan desde el RCV y los XML del SII, o desde la planilla de pagos.">
        <button v-if="puede('documentos.registro-de-compras.exportar')" class="btn btn-secundario" @click="exportar"><Icono nombre="descargar" :tamano="18" /> Exportar</button>
        <button v-if="puede('documentos.registro-de-compras.importar')" class="btn btn-primario" @click="cargando = true"><Icono nombre="mas" :tamano="18" /> Cargar documentos</button>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <Kpi etiqueta="Adeudado a proveedores" :valor="pesos(resumen.adeudado)" tono="naranja" />
        <Kpi etiqueta="En nómina de pago" :valor="pesos(resumen.en_nomina)" />
        <Kpi etiqueta="Pagado o neteado" :valor="pesos(resumen.pagado)" tono="ok" />
        <Kpi etiqueta="Por revisar" :valor="numero(resumen.por_revisar)" />
        <Kpi etiqueta="Sin cuenta de gasto" :valor="numero(resumen.sin_imputar)" :tono="resumen.sin_imputar ? 'error' : 'normal'" />
    </div>

    <div class="tarjeta">
        <div class="grid gap-3 border-b border-linea p-4 md:grid-cols-3 lg:grid-cols-6">
            <div class="relative md:col-span-3 lg:col-span-2">
                <Icono nombre="buscar" :tamano="18" class="absolute left-3 top-1/2 -translate-y-1/2 text-grafito" />
                <input v-model="f.buscar" class="campo h-11 pl-10" placeholder="Proveedor, RUT o folio" aria-label="Buscar" />
            </div>
            <select v-model="f.estado" class="campo h-11" aria-label="Estado de pago"><option value="">Todos los estados</option><option v-for="(n, k) in estados" :key="k" :value="k">{{ n }}</option></select>
            <select v-model="f.categoria" class="campo h-11" aria-label="Categoría"><option value="">Todas las categorías</option><option v-for="c in categorias" :key="c" :value="c">{{ c }}</option></select>
            <input v-model="f.desde" type="date" class="campo h-11" aria-label="Emitidos desde" />
            <input v-model="f.hasta" type="date" class="campo h-11" aria-label="Emitidos hasta" />
            <select v-model="f.tipo" class="campo h-11" aria-label="Tipo de documento"><option value="">Todos los tipos</option><option v-for="(n, k) in tipos" :key="k" :value="k">{{ n }}</option></select>
            <label class="flex items-center gap-2 text-[15px]"><input v-model="f.sin_imputar" type="checkbox" class="h-5 w-5 accent-naranja" /> Solo sin cuenta de gasto</label>
        </div>
        <div class="overflow-x-auto">
            <table v-if="documentos.data.length" class="tabla">
                <thead><tr><th>Emisión</th><th>Proveedor</th><th>Documento</th><th class="text-right">Monto</th><th>Estado de pago</th><th>Imputación</th></tr></thead>
                <tbody>
                    <tr v-for="d in documentos.data" :key="d.id">
                        <td class="num whitespace-nowrap">{{ fecha(d.fecha_emision) }}</td>
                        <td>
                            <div>{{ d.razon_social }}</div>
                            <div class="num text-[13px] text-grafito">{{ d.rut ? rut(d.rut) : '' }}</div>
                        </td>
                        <td class="whitespace-nowrap">
                            <Link :href="`/documentos/compras/${d.id}`" class="text-naranja-profundo">{{ d.tipo }} <span class="num font-semibold">N° {{ d.folio }}</span></Link>
                            <div v-if="d.tipo_servicio" class="text-[13px] text-grafito">{{ d.tipo_servicio }}</div>
                        </td>
                        <td class="num whitespace-nowrap text-right font-semibold" :class="d.es_nota_credito && 'text-estado-ok'">{{ pesos(d.monto) }}</td>
                        <td>
                            <Chip chico :tono="tono[d.estado_pago]">{{ estados[d.estado_pago] }}</Chip>
                            <div class="mt-1 text-[13px] text-grafito">
                                <span v-if="d.medio_pago">{{ d.medio_pago }}</span>
                                <span v-if="d.nomina"> · Nómina {{ d.nomina }}</span>
                            </div>
                            <div v-if="d.observacion" class="max-w-xs text-[13px] text-grafito">{{ d.observacion }}</div>
                        </td>
                        <td>
                            <div v-if="d.categoria" class="text-[13px] font-semibold">{{ d.categoria }}</div>
                            <div :class="d.cuenta ? 'text-grafito' : 'text-estado-error'">{{ d.cuenta || 'Sin cuenta de gasto' }}</div>
                            <div v-if="d.centro" class="num text-[13px] text-grafito">{{ d.centro }}</div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else titulo="Sin documentos" texto="Carga la planilla de pago a proveedores o ajusta los filtros." />
        </div>
        <Paginacion :datos="documentos" nombre="documentos" />
    </div>

    <Modal :abierto="cargando" titulo="Cargar documentos" @cerrar="cargando = false">
        <div class="mb-5 flex flex-wrap gap-2" role="tablist">
            <button v-for="(n, k) in { rcv: 'RCV del SII', xml: 'XML de facturas', planilla: 'Planilla de pagos' }" :key="k" role="tab" :aria-selected="tipoCarga === k" class="btn btn-sm" :class="tipoCarga === k ? 'btn-primario' : 'btn-secundario'" @click="tipoCarga = k; carga.clearErrors()">{{ n }}</button>
        </div>
        <form id="form-carga" class="grid gap-5" @submit.prevent="importar">
            <template v-if="tipoCarga === 'rcv'">
                <p class="text-[15px] text-grafito">En sii.cl, Registro de Compras y Ventas → Compras → Descargar detalles: sube el archivo CSV del mes. Trae neto, IVA y la fecha de recepción para aceptar o reclamar.</p>
                <Campo etiqueta="Archivo CSV" id="archivo-rcv" :error="carga.errors.archivo" obligatorio>
                    <input id="archivo-rcv" type="file" accept=".csv,text/csv" class="block w-full text-[15px]" @change="carga.archivo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                </Campo>
            </template>
            <template v-else-if="tipoCarga === 'xml'">
                <p class="text-[15px] text-grafito">Los XML que mandan los proveedores (EnvioDTE). Puedes elegir varios a la vez; se guardan junto al documento con su detalle.</p>
                <Campo etiqueta="Archivos XML" id="archivos-xml" :error="carga.errors.archivos ?? (carga.errors as Record<string, string>)['archivos.0']" obligatorio>
                    <input id="archivos-xml" type="file" multiple accept=".xml,application/xml,text/xml" class="block w-full text-[15px]" @change="carga.archivos = Array.from(($event.target as HTMLInputElement).files ?? [])" />
                </Campo>
            </template>
            <template v-else>
                <p class="text-[15px] text-grafito">
                    Planilla .xlsx con una fila por documento y columnas Emisor (RUT), Razón social, Documento, Folio, Fecha, Monto y Estado.
                    Los proveedores que no existan se crean. Volver a cargar la misma planilla actualiza los estados sin duplicar documentos.
                </p>
                <Campo etiqueta="Archivo" id="archivo" :error="carga.errors.archivo" obligatorio>
                    <input id="archivo" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="block w-full text-[15px]"
                        @change="carga.archivo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                </Campo>
                <Campo etiqueta="Centro de costo por defecto" id="centro" :error="carga.errors.centro_costo_id" ayuda="Se usa cuando el proveedor no tiene uno propio.">
                    <select id="centro" v-model="carga.centro_costo_id" class="campo h-11"><option :value="null">Automático (centro general de la empresa)</option><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
                </Campo>
            </template>
        </form>
        <template #pie>
            <button class="btn btn-secundario" @click="cargando = false">Cancelar</button>
            <button type="submit" form="form-carga" class="btn btn-primario" :disabled="carga.processing || !listo()">{{ carga.processing ? 'Cargando…' : 'Cargar' }}</button>
        </template>
    </Modal>
</template>
