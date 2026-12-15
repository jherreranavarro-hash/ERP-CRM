<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Kpi from '@/Components/Kpi.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Fila { clave: string; tipo: string; origen_tipo: string; id: number; vence: string | null; acreedor: string | null; rut: string | null; tercero_id: number | null; detalle: string; monto: number; url: string; pagable: boolean; nota: string | null }
const props = defineProps<{
    filas: Fila[];
    resumen: { vencido: number; semana: number; mes: number; total: number };
    historicos: number;
    filtros: { tipo: string | null; hasta: string | null };
    cuentasBancarias: { id: number; banco: string; numero: string; nombre: string }[];
    hoy: string;
}>();
const puede = usePermisos();
const tipos: Record<string, string> = { documento: 'Facturas y notas', honorarios: 'Honorarios', cuota: 'Préstamos y leasing', impuesto: 'Impuestos y cotizaciones' };

const f = reactive({ tipo: props.filtros.tipo ?? '', hasta: props.filtros.hasta ?? '', buscar: '' });
const consulta = () => Object.fromEntries(Object.entries({ tipo: f.tipo, hasta: f.hasta }).filter(([, v]) => v !== ''));
watch(() => [f.tipo, f.hasta], () => router.get('/tesoreria/vencimientos', consulta(), { preserveState: true, replace: true }));

const visibles = computed(() => {
    const q = f.buscar.trim().toLowerCase();
    return q ? props.filas.filter((x) => `${x.acreedor} ${x.rut} ${x.detalle}`.toLowerCase().includes(q)) : props.filas;
});
const seleccion = ref<Set<string>>(new Set());
const alternar = (x: Fila) => { const s = new Set(seleccion.value); s.has(x.clave) ? s.delete(x.clave) : s.add(x.clave); seleccion.value = s; };
const pagables = computed(() => visibles.value.filter((x) => x.pagable));
const todos = computed(() => pagables.value.length > 0 && pagables.value.every((x) => seleccion.value.has(x.clave)));
const alternarTodos = () => { seleccion.value = todos.value ? new Set() : new Set(pagables.value.map((x) => x.clave)); };
const elegidas = computed(() => props.filas.filter((x) => seleccion.value.has(x.clave)));
const totalElegido = computed(() => elegidas.value.reduce((s, x) => s + x.monto, 0));

const abierto = ref(false);
const form = useForm({ cuenta_bancaria_id: props.cuentasBancarias[0]?.id ?? null, fecha_pago: props.hoy, glosa: '', items: [] as { tipo: string; id: number }[] });
const crear = () => { form.items = elegidas.value.map((x) => ({ tipo: x.origen_tipo, id: x.id })); form.post('/tesoreria/nominas'); };

const historico = ref(false);
const formH = useForm({ cuenta_bancaria_id: props.cuentasBancarias[0]?.id ?? null });
const contabilizarHistoricos = () => formH.post('/tesoreria/pagos-historicos', { preserveScroll: true, onSuccess: () => (historico.value = false) });

const exportar = () => (window.location.href = `/tesoreria/vencimientos?${new URLSearchParams({ ...consulta(), exportar: '1' })}`);
const vencido = (x: Fila) => !!x.vence && x.vence < props.hoy;
</script>

<template>
    <Head title="Vencimientos" />
    <Encabezado titulo="Vencimientos" bajada="Todo lo que la empresa debe, por fecha: facturas aprobadas, líquidos de honorarios, cuotas de préstamos y leasing, impuestos y cotizaciones.">
        <button v-if="puede('tesoreria.vencimientos.exportar')" class="btn btn-secundario" @click="exportar"><Icono nombre="descargar" :tamano="18" /> Exportar</button>
        <button v-if="historicos && puede('tesoreria.nominas-de-pago.crear')" class="btn btn-secundario" @click="historico = true">Contabilizar pagos de la planilla ({{ historicos }})</button>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-4">
        <Kpi etiqueta="Vencido" :valor="pesos(resumen.vencido)" tono="error" />
        <Kpi etiqueta="Próximos 7 días" :valor="pesos(resumen.semana)" tono="naranja" />
        <Kpi etiqueta="Del día 8 al 30" :valor="pesos(resumen.mes)" />
        <Kpi etiqueta="Total por pagar" :valor="pesos(resumen.total)" />
    </div>

    <div class="tarjeta">
        <div class="grid gap-3 border-b border-linea p-4 md:grid-cols-4">
            <div class="relative md:col-span-2">
                <Icono nombre="buscar" :tamano="18" class="absolute left-3 top-1/2 -translate-y-1/2 text-grafito" />
                <input v-model="f.buscar" class="campo h-11 pl-10" placeholder="Acreedor, RUT o folio" aria-label="Buscar" />
            </div>
            <select v-model="f.tipo" class="campo h-11" aria-label="Tipo"><option value="">Todo</option><option v-for="(n, k) in tipos" :key="k" :value="k">{{ n }}</option></select>
            <input v-model="f.hasta" type="date" class="campo h-11" aria-label="Vence hasta" title="Vence hasta" />
        </div>
        <div v-if="seleccion.size" class="flex flex-wrap items-center justify-between gap-3 border-b border-linea bg-hormigon px-4 py-3">
            <span class="text-[15px]">{{ seleccion.size }} elegidos · <strong class="num">{{ pesos(totalElegido) }}</strong></span>
            <div class="flex gap-2">
                <button class="btn btn-secundario btn-sm" @click="seleccion = new Set()">Limpiar</button>
                <button v-if="puede('tesoreria.nominas-de-pago.crear')" class="btn btn-primario btn-sm" @click="abierto = true">Armar nómina de pago</button>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table v-if="visibles.length" class="tabla">
                <thead><tr>
                    <th class="w-px"><input type="checkbox" class="h-5 w-5" :checked="todos" :disabled="!pagables.length" aria-label="Elegir todos los pagables" @change="alternarTodos" /></th>
                    <th>Vence</th><th>Acreedor</th><th>Detalle</th><th class="text-right">Monto</th><th>Nota</th>
                </tr></thead>
                <tbody>
                    <tr v-for="x in visibles" :key="x.clave">
                        <td><input v-if="x.pagable" type="checkbox" class="h-5 w-5" :checked="seleccion.has(x.clave)" :aria-label="`Elegir ${x.detalle}`" @change="alternar(x)" /></td>
                        <td class="num whitespace-nowrap" :class="vencido(x) && 'font-semibold text-estado-error'">{{ fecha(x.vence) }}</td>
                        <td><div>{{ x.acreedor }}</div><div v-if="x.rut" class="num text-[13px] text-grafito">{{ rut(x.rut) }}</div></td>
                        <td><Link :href="x.url" class="text-naranja-profundo">{{ x.detalle }}</Link></td>
                        <td class="num whitespace-nowrap text-right">{{ pesos(x.monto) }}</td>
                        <td><Chip v-if="x.nota" chico :tono="x.nota === 'Falta contabilizar' ? 'alerta' : 'neutro'">{{ x.nota }}</Chip></td>
                    </tr>
                </tbody>
            </table>
            <Vacio v-else titulo="Nada por pagar" texto="No hay vencimientos con estos filtros." />
        </div>
    </div>

    <Modal :abierto="abierto" titulo="Armar nómina de pago" @cerrar="abierto = false">
        <p class="mb-4 text-[15px] text-grafito">{{ seleccion.size }} documentos por {{ pesos(totalElegido) }}. Las notas de crédito se descuentan del mismo proveedor. La nómina queda por aprobar; si supera el monto del mantenedor, la aprueba otra persona.</p>
        <div class="grid gap-5">
            <Campo etiqueta="Cuenta de cargo" id="cuenta-cargo" :error="form.errors.cuenta_bancaria_id" obligatorio>
                <select id="cuenta-cargo" v-model="form.cuenta_bancaria_id" class="campo h-11"><option v-for="c in cuentasBancarias" :key="c.id" :value="c.id">{{ c.banco }} {{ c.numero }} · {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Fecha de pago" id="fecha-pago" :error="form.errors.fecha_pago" obligatorio><input id="fecha-pago" v-model="form.fecha_pago" type="date" :min="hoy" class="campo h-11" /></Campo>
            <Campo etiqueta="Glosa" id="glosa-nomina" :error="form.errors.glosa"><input id="glosa-nomina" v-model="form.glosa" class="campo h-11" maxlength="200" /></Campo>
            <p v-if="form.errors.items" class="text-[14px] text-estado-error">{{ form.errors.items }}</p>
        </div>
        <template #pie>
            <button class="btn btn-secundario" @click="abierto = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="form.processing || !form.cuenta_bancaria_id" @click="crear">Crear nómina</button>
        </template>
    </Modal>

    <Modal :abierto="historico" titulo="Contabilizar pagos de la planilla" @cerrar="historico = false">
        <p class="mb-4 text-[15px] text-grafito">Hay {{ historicos }} documentos que la planilla marca como pagados (o neteados) y ya están contabilizados, pero sin asiento de pago. Se registra un asiento por documento contra la cuenta bancaria elegida, con la fecha de vencimiento del documento; los neteados van contra la cuenta por cobrar a relacionadas.</p>
        <Campo etiqueta="Cuenta bancaria" id="cuenta-historico" :error="formH.errors.cuenta_bancaria_id" obligatorio>
            <select id="cuenta-historico" v-model="formH.cuenta_bancaria_id" class="campo h-11"><option v-for="c in cuentasBancarias" :key="c.id" :value="c.id">{{ c.banco }} {{ c.numero }} · {{ c.nombre }}</option></select>
        </Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="historico = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="formH.processing || !formH.cuenta_bancaria_id" @click="contabilizarHistoricos">Contabilizar</button>
        </template>
    </Modal>
</template>
