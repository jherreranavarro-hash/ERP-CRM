<script setup lang="ts">
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import MenuAcciones from '@/Components/MenuAcciones.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Fila { id: number; tipo: string; periodo: string; descripcion: string | null; monto: number; vencimiento: string; estado: string; pagado_el: string | null; vencida: boolean }
interface Propuesta {
    iva_debito: number; iva_credito: number; remanente_anterior: number; iva_a_pagar: number; remanente_siguiente: number;
    retencion_honorarios: number; base_ppm: number; tasa_ppm: number; ppm: number; total: number; documentos: number; boletas: number; iva_estimado: number;
}
const props = defineProps<{
    obligaciones: Fila[];
    periodo: string;
    propuesta: Propuesta;
    f29: { id: number; estado: string; monto: number } | null;
    vencimiento_f29: string;
    vencimiento_cotizaciones: string;
    tipos: Record<string, string>;
    cuentasBancarias: { id: number; banco: string; numero: string; nombre: string }[];
}>();
const puede = usePermisos();

const p29 = useForm({ periodo: props.periodo, iva_debito: props.propuesta.iva_debito, base_ppm: props.propuesta.base_ppm, remanente_anterior: props.propuesta.remanente_anterior });
const recalcular = () => router.get('/acreedores/impuestos', { periodo: p29.periodo, iva_debito: p29.iva_debito, base_ppm: p29.base_ppm, remanente_anterior: p29.remanente_anterior }, { preserveState: true, preserveScroll: true, replace: true });
const cambiarPeriodo = () => router.get('/acreedores/impuestos', { periodo: p29.periodo }, { replace: true });
const guardarF29 = () => p29.post('/acreedores/impuestos/f29', { preserveScroll: true });

const hoy = new Date().toISOString().slice(0, 10);
const abierto = ref(false);
const form = useForm({ tipo: 'cotizaciones', periodo: props.periodo, descripcion: '', monto: null as number | null, vencimiento: '' });
const guardar = () => form.post('/acreedores/impuestos', { preserveScroll: true, onSuccess: () => { abierto.value = false; form.reset(); } });

const pagando = ref<Fila | null>(null);
const fechaPago = ref(hoy);
const cuentaPago = ref<number | null>(props.cuentasBancarias[0]?.id ?? null);
const pagar = () => router.post(`/acreedores/impuestos/${pagando.value!.id}/pagar`, { fecha: fechaPago.value, cuenta_bancaria_id: pagando.value!.tipo === 'f29' ? cuentaPago.value : null }, { preserveScroll: true, onSuccess: () => (pagando.value = null) });
const eliminar = (f: Fila) => confirm(`¿Eliminar ${props.tipos[f.tipo]} de ${f.periodo}?`) && router.delete(`/acreedores/impuestos/${f.id}`, { preserveScroll: true });
</script>

<template>
    <Head title="Impuestos y cotizaciones" />
    <Encabezado titulo="Impuestos y cotizaciones" bajada="Vencimientos tributarios y previsionales de la empresa. El F29 se propone con el IVA crédito del libro de compras y la retención de las boletas de honorarios; el débito y la base del PPM se ingresan.">
        <button v-if="puede('acreedores.impuestos.crear')" class="btn btn-primario" @click="abierto = true"><Icono nombre="mas" :tamano="18" /> Nueva obligación</button>
    </Encabezado>

    <section class="tarjeta mb-6 p-5">
        <div class="mb-4 flex flex-wrap items-end gap-3">
            <h2 class="titulo-ancho text-[18px] font-bold">Propuesta de F29</h2>
            <input v-model="p29.periodo" type="month" class="campo h-11 w-auto" aria-label="Período" @change="cambiarPeriodo" />
            <Chip v-if="f29" :tono="f29.estado === 'pagado' ? 'ok' : 'info'">{{ f29.estado === 'pagado' ? 'Pagado' : `Guardado por ${pesos(f29.monto)}` }}</Chip>
            <span class="text-[14px] text-grafito">Vence el {{ fecha(vencimiento_f29) }}</span>
        </div>
        <div class="grid gap-6 lg:grid-cols-2">
            <form class="grid gap-4 sm:grid-cols-3" @submit.prevent="recalcular">
                <Campo etiqueta="IVA débito (ventas)" id="debito" :error="p29.errors.iva_debito"><input id="debito" v-model.number="p29.iva_debito" type="number" min="0" class="campo num h-11" @change="recalcular" /></Campo>
                <Campo etiqueta="Remanente del mes anterior" id="remanente" :error="p29.errors.remanente_anterior"><input id="remanente" v-model.number="p29.remanente_anterior" type="number" min="0" class="campo num h-11" @change="recalcular" /></Campo>
                <Campo etiqueta="Ingresos netos (base PPM)" id="base" :error="p29.errors.base_ppm"><input id="base" v-model.number="p29.base_ppm" type="number" min="0" class="campo num h-11" @change="recalcular" /></Campo>
            </form>
            <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-[15px]">
                <dt>IVA crédito ({{ propuesta.documentos }} documentos)</dt><dd class="num text-right">{{ pesos(propuesta.iva_credito) }}</dd>
                <dt>IVA a pagar</dt><dd class="num text-right">{{ pesos(propuesta.iva_a_pagar) }}</dd>
                <dt>Remanente para el mes siguiente</dt><dd class="num text-right">{{ pesos(propuesta.remanente_siguiente) }}</dd>
                <dt>Retención de honorarios ({{ propuesta.boletas }} boletas)</dt><dd class="num text-right">{{ pesos(propuesta.retencion_honorarios) }}</dd>
                <dt>PPM ({{ propuesta.tasa_ppm.toString().replace('.', ',') }} %)</dt><dd class="num text-right">{{ pesos(propuesta.ppm) }}</dd>
                <dt class="font-semibold">Total a pagar</dt><dd class="num text-right text-lg font-semibold">{{ pesos(propuesta.total) }}</dd>
            </dl>
        </div>
        <p v-if="propuesta.iva_estimado" class="mt-4 rounded bg-estado-alerta-bg p-3 text-[14px] text-estado-alerta">{{ propuesta.iva_estimado }} documentos del período tienen el IVA estimado desde la planilla. Carga el RCV del mes antes de declarar.</p>
        <div v-if="puede('acreedores.impuestos.crear') && f29?.estado !== 'pagado'" class="mt-4 flex justify-end">
            <button class="btn btn-primario" :disabled="p29.processing" @click="guardarF29">{{ f29 ? 'Actualizar F29' : 'Guardar F29 del período' }}</button>
        </div>
    </section>

    <div class="tarjeta overflow-x-auto">
        <table v-if="obligaciones.length" class="tabla">
            <thead><tr><th>Vence</th><th>Obligación</th><th>Período</th><th class="text-right">Monto</th><th>Estado</th><th class="w-px"></th></tr></thead>
            <tbody>
                <tr v-for="o in obligaciones" :key="o.id">
                    <td class="num whitespace-nowrap">{{ fecha(o.vencimiento) }}</td>
                    <td><div>{{ tipos[o.tipo] }}</div><div v-if="o.descripcion" class="text-[13px] text-grafito">{{ o.descripcion }}</div></td>
                    <td class="num">{{ o.periodo }}</td>
                    <td class="num text-right font-semibold">{{ pesos(o.monto) }}</td>
                    <td>
                        <Chip v-if="o.estado === 'pagado'" chico tono="ok">Pagado {{ fecha(o.pagado_el) }}</Chip>
                        <Chip v-else-if="o.vencida" chico tono="error">Vencido</Chip>
                        <Chip v-else chico tono="alerta">Pendiente</Chip>
                    </td>
                    <td class="whitespace-nowrap text-right">
                        <div v-if="o.estado === 'pendiente'" class="flex justify-end gap-2">
                            <button v-if="puede('acreedores.impuestos.editar')" class="btn btn-secundario btn-sm" @click="pagando = o; fechaPago = hoy">Marcar pagado</button>
                            <MenuAcciones v-if="puede('acreedores.impuestos.eliminar')" :acciones="[{ etiqueta: 'Eliminar', peligro: true, accion: () => eliminar(o) }]" />
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
        <Vacio v-else titulo="Sin obligaciones registradas" texto="Guarda el F29 del período o registra cotizaciones, patente o contribuciones." />
    </div>

    <Modal :abierto="abierto" titulo="Nueva obligación tributaria o previsional" @cerrar="abierto = false">
        <form id="form-fiscal" class="grid gap-5 sm:grid-cols-2" @submit.prevent="guardar">
            <Campo etiqueta="Tipo" id="tipo" :error="form.errors.tipo" obligatorio>
                <select id="tipo" v-model="form.tipo" class="campo h-11"><option v-for="[k, n] in Object.entries(tipos).filter(([k]) => k !== 'f29')" :key="k" :value="k">{{ n }}</option></select>
            </Campo>
            <Campo etiqueta="Período" id="periodo-n" :error="form.errors.periodo" obligatorio><input id="periodo-n" v-model="form.periodo" type="month" class="campo h-11" /></Campo>
            <Campo etiqueta="Monto" id="monto" :error="form.errors.monto" obligatorio><input id="monto" v-model.number="form.monto" type="number" min="0" class="campo num h-11" /></Campo>
            <Campo etiqueta="Vencimiento" id="venc" :error="form.errors.vencimiento" :ayuda="form.tipo === 'cotizaciones' ? `Si lo dejas vacío: ${fecha(vencimiento_cotizaciones)}.` : 'Si lo dejas vacío: fin del mes siguiente.'"><input id="venc" v-model="form.vencimiento" type="date" class="campo h-11" /></Campo>
            <Campo etiqueta="Descripción" id="desc" :error="form.errors.descripcion" class="sm:col-span-2"><input id="desc" v-model="form.descripcion" class="campo h-11" maxlength="200" /></Campo>
        </form>
        <template #pie>
            <button class="btn btn-secundario" @click="abierto = false">Cancelar</button>
            <button type="submit" form="form-fiscal" class="btn btn-primario" :disabled="form.processing">Registrar</button>
        </template>
    </Modal>

    <Modal :abierto="pagando !== null" titulo="Marcar como pagado" @cerrar="pagando = null">
        <p class="mb-4 text-[15px]">{{ pagando ? tipos[pagando.tipo] : '' }} de {{ pagando?.periodo }} por {{ pesos(pagando?.monto) }}.
            <template v-if="pagando?.tipo === 'f29'">Pagado desde una cuenta bancaria se registra el asiento: Impuestos por pagar (que nace en la centralización del cierre) contra Banco.</template>
            <template v-else>No genera asiento: regístralo en la conciliación bancaria cuando aparezca en la cartola.</template>
        </p>
        <div class="grid gap-5">
            <Campo etiqueta="Fecha de pago" id="fecha-pago-f" obligatorio><input id="fecha-pago-f" v-model="fechaPago" type="date" :max="hoy" class="campo h-11" /></Campo>
            <Campo v-if="pagando?.tipo === 'f29'" etiqueta="Pagado desde" id="cuenta-pago-f">
                <select id="cuenta-pago-f" v-model="cuentaPago" class="campo h-11"><option :value="null">Sin asiento</option><option v-for="c in cuentasBancarias" :key="c.id" :value="c.id">{{ c.banco }} {{ c.numero }} · {{ c.nombre }}</option></select>
            </Campo>
        </div>
        <template #pie>
            <button class="btn btn-secundario" @click="pagando = null">Cancelar</button>
            <button class="btn btn-primario" :disabled="!fechaPago" @click="pagar">Marcar pagado</button>
        </template>
    </Modal>
</template>
