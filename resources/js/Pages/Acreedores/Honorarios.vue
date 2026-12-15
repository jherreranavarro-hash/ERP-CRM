<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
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
import { fecha, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Boleta {
    id: number; numero: number; fecha: string; rut: string | null; prestador: string | null; monto_bruto: number; tasa_retencion: number; retencion: number; liquido: number;
    retiene: string; cuenta: string | null; centro: string | null; estado: string; creador: string | null; creado_por_mi: boolean; asiento_id: number | null;
}
const props = defineProps<{
    boletas: Paginado<Boleta>;
    totales: { bruto: number; retencion: number; liquido: number };
    filtros: { mes?: string; estado?: string; buscar?: string };
    estados: Record<string, string>;
    tasa: number;
    prestadores: { id: number; rut: string; razon_social: string; tipo: string; cuenta_gasto_id: number | null; centro_costo_id: number | null }[];
    cuentas: { id: number; codigo: string; nombre: string; clave: string | null }[];
    centros: { id: number; codigo: string; nombre: string }[];
}>();
const puede = usePermisos();

const f = reactive({ mes: props.filtros.mes ?? '', estado: props.filtros.estado ?? '', buscar: props.filtros.buscar ?? '' });
const consulta = () => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
let t: ReturnType<typeof setTimeout>;
watch(f, () => { clearTimeout(t); t = setTimeout(() => router.get('/acreedores/honorarios', consulta(), { preserveState: true, replace: true }), 300); });

const hoy = new Date().toISOString().slice(0, 10);
const cuentaHonorarios = props.cuentas.find((c) => c.clave === 'honorarios')?.id ?? null;
const abierto = ref(false);
const form = useForm({ tercero_id: null as number | null, numero: null as number | null, fecha: hoy, monto_bruto: null as number | null, retiene: 'receptor', cuenta_id: cuentaHonorarios, centro_costo_id: props.centros[0]?.id ?? null, glosa: '' });
watch(() => form.tercero_id, (id) => {
    const p = props.prestadores.find((x) => x.id === id);
    if (p?.cuenta_gasto_id) form.cuenta_id = p.cuenta_gasto_id;
    if (p?.centro_costo_id) form.centro_costo_id = p.centro_costo_id;
});
const retencion = computed(() => (form.retiene === 'receptor' ? Math.round(((form.monto_bruto ?? 0) * props.tasa) / 100) : 0));
const guardar = () => form.post('/acreedores/honorarios', { preserveScroll: true, onSuccess: () => { abierto.value = false; form.reset(); } });

const cargando = ref(false);
const carga = useForm<{ archivo: File | null }>({ archivo: null });
const importar = () => carga.post('/acreedores/honorarios/importar', { forceFormData: true, preserveScroll: true, onSuccess: () => { cargando.value = false; carga.reset(); } });

const anulando = ref<Boleta | null>(null);
const motivo = ref('');
const anular = () => router.post(`/acreedores/honorarios/${anulando.value!.id}/anular`, { motivo: motivo.value }, { preserveScroll: true, onSuccess: () => { anulando.value = null; motivo.value = ''; } });
const aprobar = (b: Boleta) => router.post(`/acreedores/honorarios/${b.id}/aprobar`, {}, { preserveScroll: true });
const exportar = () => (window.location.href = `/acreedores/honorarios?${new URLSearchParams({ ...consulta(), exportar: '1' })}`);
const tono: Record<string, 'alerta' | 'ok' | 'neutro'> = { pendiente: 'alerta', contabilizada: 'ok', anulada: 'neutro' };
</script>

<template>
    <Head title="Boletas de honorarios" />
    <Encabezado titulo="Boletas de honorarios" :bajada="`La empresa retiene el ${tasa.toString().replace('.', ',')} % del bruto (mantenedor tributario) y paga el líquido. Se contabiliza el gasto al centro, la retención por pagar y el líquido por pagar.`">
        <button v-if="puede('acreedores.honorarios.exportar')" class="btn btn-secundario" @click="exportar"><Icono nombre="descargar" :tamano="18" /> Exportar</button>
        <button v-if="puede('acreedores.honorarios.crear')" class="btn btn-secundario" @click="cargando = true">Cargar informe del SII</button>
        <button v-if="puede('acreedores.honorarios.crear')" class="btn btn-primario" @click="abierto = true"><Icono nombre="mas" :tamano="18" /> Nueva boleta</button>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Bruto contabilizado" :valor="pesos(totales.bruto)" />
        <Kpi etiqueta="Retención a declarar en F29" :valor="pesos(totales.retencion)" tono="naranja" />
        <Kpi etiqueta="Líquido a pagar a prestadores" :valor="pesos(totales.liquido)" />
    </div>

    <div class="tarjeta">
        <div class="grid gap-3 border-b border-linea p-4 md:grid-cols-4">
            <div class="relative md:col-span-2">
                <Icono nombre="buscar" :tamano="18" class="absolute left-3 top-1/2 -translate-y-1/2 text-grafito" />
                <input v-model="f.buscar" class="campo h-11 pl-10" placeholder="Prestador o RUT" aria-label="Buscar" />
            </div>
            <input v-model="f.mes" type="month" class="campo h-11" aria-label="Mes" />
            <select v-model="f.estado" class="campo h-11" aria-label="Estado"><option value="">Todos los estados</option><option v-for="(n, k) in estados" :key="k" :value="k">{{ n }}</option></select>
        </div>
        <div class="overflow-x-auto">
            <table v-if="boletas.data.length" class="tabla">
                <thead><tr><th>Fecha</th><th>Prestador</th><th>Boleta</th><th class="text-right">Bruto</th><th class="text-right">Retención</th><th class="text-right">Líquido</th><th>Imputación</th><th>Estado</th><th class="w-px"></th></tr></thead>
                <tbody>
                    <tr v-for="b in boletas.data" :key="b.id">
                        <td class="num whitespace-nowrap">{{ fecha(b.fecha) }}</td>
                        <td><div>{{ b.prestador }}</div><div class="num text-[13px] text-grafito">{{ b.rut ? rut(b.rut) : '' }}</div></td>
                        <td class="num">N° {{ b.numero }}</td>
                        <td class="num text-right">{{ pesos(b.monto_bruto) }}</td>
                        <td class="num text-right">{{ pesos(b.retencion) }}<div class="text-[13px] text-grafito">{{ b.retiene === 'emisor' ? 'Retiene el emisor' : `${b.tasa_retencion} %` }}</div></td>
                        <td class="num text-right font-semibold">{{ pesos(b.liquido) }}</td>
                        <td class="text-[14px] text-grafito"><div>{{ b.cuenta }}</div><div class="num">{{ b.centro }}</div></td>
                        <td><Chip chico :tono="tono[b.estado]">{{ estados[b.estado] }}</Chip></td>
                        <td class="whitespace-nowrap text-right">
                            <div class="flex justify-end gap-2">
                                <button v-if="b.estado === 'pendiente' && puede('acreedores.honorarios.aprobar') && !b.creado_por_mi" class="btn btn-primario btn-sm" @click="aprobar(b)">Aprobar</button>
                                <Link v-if="b.asiento_id" :href="`/finanzas/asientos/${b.asiento_id}`" class="btn btn-secundario btn-sm">Asiento</Link>
                                <button v-if="b.estado !== 'anulada' && puede('acreedores.honorarios.eliminar')" class="btn btn-secundario btn-sm" @click="anulando = b">Anular</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else titulo="Sin boletas" texto="Regístralas a mano o carga el informe de boletas recibidas del SII." />
        </div>
        <Paginacion :datos="boletas" nombre="boletas" />
    </div>

    <Modal :abierto="abierto" titulo="Nueva boleta de honorarios" ancho="lg" @cerrar="abierto = false">
        <form id="form-boleta" class="grid gap-5 sm:grid-cols-2" @submit.prevent="guardar">
            <Campo etiqueta="Prestador" id="prestador" :error="form.errors.tercero_id" obligatorio ayuda="Créalo antes en Proveedores y acreedores, tipo Honorarios.">
                <select id="prestador" v-model="form.tercero_id" class="campo h-11"><option :value="null">Elige</option><option v-for="p in prestadores" :key="p.id" :value="p.id">{{ p.razon_social }} · {{ rut(p.rut) }}</option></select>
            </Campo>
            <Campo etiqueta="N° de boleta" id="numero" :error="form.errors.numero" obligatorio><input id="numero" v-model.number="form.numero" type="number" min="1" class="campo num h-11" /></Campo>
            <Campo etiqueta="Fecha" id="fecha" :error="form.errors.fecha" obligatorio><input id="fecha" v-model="form.fecha" type="date" :max="hoy" class="campo h-11" /></Campo>
            <Campo etiqueta="Monto bruto" id="bruto" :error="form.errors.monto_bruto" obligatorio><input id="bruto" v-model.number="form.monto_bruto" type="number" min="1" class="campo num h-11" /></Campo>
            <Campo etiqueta="¿Quién retiene el impuesto?" id="retiene" :error="form.errors.retiene" obligatorio>
                <select id="retiene" v-model="form.retiene" class="campo h-11"><option value="receptor">La empresa (lo normal)</option><option value="emisor">El prestador (boleta sin retención)</option></select>
            </Campo>
            <div class="grid content-end pb-2 text-[15px]"><span>Retención {{ pesos(retencion) }} · Líquido <strong>{{ pesos((form.monto_bruto ?? 0) - retencion) }}</strong></span></div>
            <Campo etiqueta="Cuenta de gasto" id="cuenta" :error="form.errors.cuenta_id" obligatorio>
                <select id="cuenta" v-model="form.cuenta_id" class="campo h-11"><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Centro de costo" id="centro" :error="form.errors.centro_costo_id" obligatorio>
                <select id="centro" v-model="form.centro_costo_id" class="campo h-11"><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Glosa" id="glosa" :error="form.errors.glosa" class="sm:col-span-2"><input id="glosa" v-model="form.glosa" class="campo h-11" maxlength="200" /></Campo>
        </form>
        <template #pie>
            <button class="btn btn-secundario" @click="abierto = false">Cancelar</button>
            <button type="submit" form="form-boleta" class="btn btn-primario" :disabled="form.processing">Registrar</button>
        </template>
    </Modal>

    <Modal :abierto="cargando" titulo="Cargar boletas recibidas" @cerrar="cargando = false">
        <p class="mb-4 text-[15px] text-grafito">En sii.cl, Boletas de honorarios electrónicas → Emisor de boleta de terceros / Receptor → Consultar boletas recibidas, descarga el informe (CSV o Excel). Se usan las columnas N° Boleta, Fecha, Estado, Rut Emisor, Nombre, Brutos y Retenido. Las anuladas se omiten y las que ya estaban no se duplican.</p>
        <Campo etiqueta="Archivo" id="archivo-bhe" :error="carga.errors.archivo" obligatorio>
            <input id="archivo-bhe" type="file" accept=".csv,.xlsx,text/csv" class="block w-full text-[15px]" @change="carga.archivo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
        </Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="cargando = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="carga.processing || !carga.archivo" @click="importar">Cargar</button>
        </template>
    </Modal>

    <Modal :abierto="anulando !== null" :titulo="`Anular boleta N° ${anulando?.numero}`" @cerrar="anulando = null">
        <Campo etiqueta="Motivo" id="motivo-bhe" obligatorio ayuda="Si estaba contabilizada se registra un asiento de reverso."><textarea id="motivo-bhe" v-model="motivo" class="campo min-h-24" maxlength="200"></textarea></Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="anulando = null">Cancelar</button>
            <button class="btn btn-primario" :disabled="!motivo.trim()" @click="anular">Anular</button>
        </template>
    </Modal>
</template>
