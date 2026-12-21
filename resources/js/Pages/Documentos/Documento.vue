<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, fechaHora, numero, pesos, rut } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Linea { cuenta_id: number | null; centro_costo_id: number | null; monto: number; glosa: string | null }
const props = defineProps<{
    documento: {
        id: number; tipo: string; tipo_dte: number; folio: number;
        tercero: { id: number | null; rut: string | null; razon_social: string | null; giro: string | null };
        fecha_emision: string | null; fecha_vencimiento: string | null; fecha_recepcion: string | null;
        monto_neto: number | null; monto_exento: number | null; monto_iva: number | null; iva_no_recuperable: number | null; monto_total: number;
        iva_credito: number; costo: number; montos_estimados: boolean;
        estado_pago: string; medio_pago: string | null; nomina: number | null; categoria: string | null; tipo_servicio: string | null; observacion: string | null; origen: string; en_rcv: boolean;
        tiene_xml: boolean; detalle: { nombre: string; cantidad: number | null; precio: number | null; monto: number }[];
        estado_sii: string; reclamo_codigo: string | null; reclamo_at: string | null; plazo_reclamo: string | null; puede_responder: boolean;
        estado_imputacion: string; imputable: boolean; historico: boolean; motivo_rechazo: string | null; imputador: string | null; imputado_at: string | null; imputado_por_mi: boolean;
        aprobador: string | null; aprobado_at: string | null; asiento: { id: number; numero: number } | null;
    };
    lineas: Linea[];
    cuentas: { id: number; codigo: string; nombre: string; tipo: string; exige_centro_costo: boolean }[];
    centros: { id: number; codigo: string; nombre: string; unidad: string | null }[];
    estados: Record<string, string>;
    reclamos: Record<string, string>;
    imputaciones: Record<string, string>;
}>();
const puede = usePermisos();
const d = computed(() => props.documento);

const form = useForm<{ lineas: Linea[] }>({
    lineas: props.lineas.length ? props.lineas.map((l) => ({ ...l })) : [{ cuenta_id: null, centro_costo_id: null, monto: props.documento.costo, glosa: null }],
});
const suma = computed(() => form.lineas.reduce((s, l) => s + (Number(l.monto) || 0), 0));
const diferencia = computed(() => d.value.costo - suma.value);
const editable = computed(() => d.value.imputable && !d.value.historico && d.value.estado_imputacion !== 'aprobado' && puede('documentos.por-imputar.editar'));
const cuenta = (id: number | null) => props.cuentas.find((c) => c.id === id);

function agregar() {
    form.lineas.push({ cuenta_id: form.lineas.at(-1)?.cuenta_id ?? null, centro_costo_id: null, monto: Math.max(diferencia.value, 0), glosa: null });
}
function quitar(i: number) {
    form.lineas.splice(i, 1);
}
function repartirIgual() {
    const n = form.lineas.length;
    const base = Math.floor(d.value.costo / n);
    form.lineas.forEach((l, i) => (l.monto = i === n - 1 ? d.value.costo - base * (n - 1) : base));
}
const guardar = () => form.post(`/documentos/compras/${d.value.id}/imputar`, { preserveScroll: true });

const motivo = ref('');
const pidiendo = ref<null | 'rechazar' | 'anular'>(null);
const accion = (ruta: string, datos: Record<string, string> = {}) => router.post(`/documentos/compras/${d.value.id}/${ruta}`, datos, { preserveScroll: true, onSuccess: () => { pidiendo.value = null; motivo.value = ''; } });
function responder(codigo: string) {
    if (confirm(`¿Registrar en el SII: «${props.reclamos[codigo]}»? Esta respuesta no se puede cambiar.`)) accion('responder', { codigo });
}

const tonoPago: Record<string, 'neutro' | 'alerta' | 'info' | 'ok' | 'naranja'> = { pendiente: 'alerta', en_nomina: 'info', pagado: 'ok', neteado: 'ok', nulo: 'neutro', revisar: 'naranja' };
const tonoImp: Record<string, 'alerta' | 'info' | 'ok'> = { pendiente: 'alerta', imputado: 'info', aprobado: 'ok' };
</script>

<template>
    <Head :title="`${d.tipo} N° ${d.folio}`" />
    <Encabezado :titulo="`${d.tipo} N° ${d.folio}`" :bajada="`${d.tercero.razon_social ?? ''} · ${d.tercero.rut ? rut(d.tercero.rut) : ''}`" volver="/documentos/registro-de-compras">
        <a v-if="d.tiene_xml" :href="`/documentos/compras/${d.id}/xml`" class="btn btn-secundario"><Icono nombre="descargar" :tamano="18" /> XML</a>
    </Encabezado>

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="tarjeta p-5 lg:col-span-2">
            <h2 class="titulo-ancho text-[18px] font-bold mb-4">Montos</h2>
            <dl class="grid gap-4 sm:grid-cols-3">
                <div><dt class="etiqueta">Emisión</dt><dd class="num">{{ fecha(d.fecha_emision) }}</dd></div>
                <div><dt class="etiqueta">Vencimiento</dt><dd class="num">{{ fecha(d.fecha_vencimiento) }}</dd></div>
                <div><dt class="etiqueta">Recepción SII</dt><dd class="num">{{ d.fecha_recepcion ? fecha(d.fecha_recepcion) : 'No informada' }}</dd></div>
                <div><dt class="etiqueta">Neto</dt><dd class="num">{{ d.montos_estimados ? '—' : pesos(d.monto_neto) }}</dd></div>
                <div><dt class="etiqueta">Exento</dt><dd class="num">{{ d.montos_estimados ? '—' : pesos(d.monto_exento) }}</dd></div>
                <div><dt class="etiqueta">IVA crédito</dt><dd class="num">{{ pesos(d.iva_credito) }}<span v-if="d.montos_estimados" class="text-[13px] text-grafito"> (estimado)</span></dd></div>
                <div v-if="d.iva_no_recuperable"><dt class="etiqueta">IVA no recuperable</dt><dd class="num">{{ pesos(d.iva_no_recuperable) }}</dd></div>
                <div><dt class="etiqueta">Total</dt><dd class="num text-lg font-semibold">{{ pesos(d.monto_total) }}</dd></div>
                <div><dt class="etiqueta">A imputar (costo)</dt><dd class="num text-lg font-semibold">{{ pesos(d.costo) }}</dd></div>
            </dl>
            <p v-if="d.montos_estimados" class="mt-4 rounded bg-estado-alerta-bg p-3 text-[14px] text-estado-alerta">
                Este documento vino de la planilla, sin neto ni IVA. Se estimó el IVA en 19 % del total. Carga el RCV o el XML del mes para usar los montos del SII.
            </p>
            <p v-if="d.observacion" class="mt-4 text-[14px] text-grafito">{{ d.observacion }}</p>

            <template v-if="d.detalle.length">
                <h3 class="mb-2 mt-6 font-semibold">Detalle del XML</h3>
                <table class="tabla">
                    <thead><tr><th>Ítem</th><th class="text-right">Cantidad</th><th class="text-right">Precio</th><th class="text-right">Monto</th></tr></thead>
                    <tbody><tr v-for="(l, i) in d.detalle" :key="i"><td>{{ l.nombre }}</td><td class="num text-right">{{ l.cantidad ?? '—' }}</td><td class="num text-right">{{ l.precio !== null ? pesos(l.precio) : '—' }}</td><td class="num text-right">{{ pesos(l.monto) }}</td></tr></tbody>
                </table>
            </template>
        </section>

        <aside class="grid content-start gap-6">
            <section class="tarjeta p-5">
                <h2 class="titulo-ancho text-[18px] font-bold mb-3">Pago</h2>
                <Chip :tono="tonoPago[d.estado_pago]">{{ estados[d.estado_pago] }}</Chip>
                <p class="mt-2 text-[14px] text-grafito"><span v-if="d.medio_pago">{{ d.medio_pago }}</span><span v-if="d.nomina"> · Nómina {{ d.nomina }}</span></p>
                <p v-if="d.categoria" class="mt-1 text-[14px]">{{ d.categoria }}<span v-if="d.tipo_servicio" class="text-grafito"> · {{ d.tipo_servicio }}</span></p>
            </section>

            <section class="tarjeta p-5">
                <h2 class="titulo-ancho text-[18px] font-bold mb-3">SII</h2>
                <p class="text-[14px]">
                    <Chip chico :tono="d.en_rcv ? 'ok' : 'neutro'">{{ d.en_rcv ? 'En el RCV' : 'Aún no está en el RCV' }}</Chip>
                </p>
                <template v-if="d.estado_sii !== 'sin_accion'">
                    <p class="mt-3"><Chip :tono="d.estado_sii === 'aceptado' ? 'ok' : 'error'">{{ d.estado_sii === 'aceptado' ? 'Aceptado' : 'Reclamado' }}</Chip></p>
                    <p class="mt-1 text-[14px] text-grafito">{{ reclamos[d.reclamo_codigo ?? ''] }} · {{ fechaHora(d.reclamo_at) }}</p>
                </template>
                <template v-else-if="d.puede_responder && puede('documentos.reclamos-sii.editar')">
                    <p class="mt-3 text-[14px] text-grafito">Plazo para responder: hasta el {{ fecha(d.plazo_reclamo) }}.</p>
                    <div class="mt-3 grid gap-2">
                        <button class="btn btn-secundario btn-sm" @click="responder('ACD')">Aceptar contenido</button>
                        <button class="btn btn-secundario btn-sm" @click="responder('ERM')">Dar recibo de mercaderías o servicios</button>
                        <button class="btn btn-secundario btn-sm text-estado-error" @click="responder('RCD')">Reclamar contenido</button>
                        <button class="btn btn-secundario btn-sm text-estado-error" @click="responder('RFP')">Reclamar falta parcial</button>
                        <button class="btn btn-secundario btn-sm text-estado-error" @click="responder('RFT')">Reclamar falta total</button>
                    </div>
                </template>
                <p v-else class="mt-3 text-[14px] text-grafito">{{ d.fecha_recepcion ? 'Pasó el plazo de 8 días: el SII lo da por aceptado.' : 'Sin fecha de recepción: carga el RCV para poder responder.' }}</p>
            </section>
        </aside>
    </div>

    <section class="tarjeta mt-6 p-5">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <h2 class="titulo-ancho text-[18px] font-bold">Imputación</h2>
                <Chip :tono="tonoImp[d.estado_imputacion]">{{ imputaciones[d.estado_imputacion] }}</Chip>
            </div>
            <div class="flex flex-wrap gap-2">
                <template v-if="d.estado_imputacion === 'imputado' && puede('documentos.por-imputar.aprobar')">
                    <button class="btn btn-secundario" @click="pidiendo = 'rechazar'">Rechazar reparto</button>
                    <button class="btn btn-primario" :disabled="d.imputado_por_mi" :title="d.imputado_por_mi ? 'Quien imputa no aprueba: debe hacerlo otra persona.' : ''" @click="accion('aprobar')">Aprobar y contabilizar</button>
                </template>
                <button v-if="d.estado_imputacion === 'aprobado' && puede('documentos.por-imputar.eliminar')" class="btn btn-secundario" @click="pidiendo = 'anular'">Anular contabilización</button>
            </div>
        </div>

        <p v-if="!d.imputable" class="text-[15px] text-grafito">Este documento no se imputa: está nulo, reclamado o es una guía de despacho.</p>
        <p v-else-if="d.historico" class="text-[15px] text-grafito">Recibido antes del inicio de la contabilidad en este sistema: no se imputa aquí. Su deuda entra con el saldo inicial de proveedores y se paga desde Tesorería → Vencimientos.</p>
        <template v-else>
            <p v-if="d.motivo_rechazo" class="mb-4 rounded bg-estado-error-bg p-3 text-[14px] text-estado-error">Reparto rechazado: {{ d.motivo_rechazo }}</p>
            <p v-if="d.imputador" class="mb-1 text-[14px] text-grafito">Imputado por {{ d.imputador }} el {{ fechaHora(d.imputado_at) }}.</p>
            <p v-if="d.aprobador" class="mb-1 text-[14px] text-grafito">Aprobado por {{ d.aprobador }} el {{ fechaHora(d.aprobado_at) }}.
                <Link v-if="d.asiento" :href="`/finanzas/asientos/${d.asiento.id}`" class="font-semibold text-naranja-profundo">Ver asiento N° {{ d.asiento.numero }}</Link>
            </p>
            <p v-if="d.estado_imputacion === 'pendiente' && lineas.length" class="mb-3 text-[14px] text-grafito">Reparto sugerido según el último documento del proveedor o su imputación por defecto. Revísalo y guarda.</p>

            <div class="overflow-x-auto">
                <table class="tabla">
                    <thead><tr><th>Cuenta</th><th>Centro de costo</th><th>Glosa</th><th class="text-right">Monto</th><th v-if="editable" class="w-px"></th></tr></thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lineas" :key="i">
                            <td class="min-w-64">
                                <select v-model="l.cuenta_id" class="campo h-10" :disabled="!editable" :aria-label="`Cuenta línea ${i + 1}`">
                                    <option :value="null">Elige una cuenta</option>
                                    <option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option>
                                </select>
                                <p v-if="form.errors[`lineas.${i}.cuenta_id` as keyof typeof form.errors]" class="mt-1 text-[13px] text-estado-error">{{ form.errors[`lineas.${i}.cuenta_id` as keyof typeof form.errors] }}</p>
                            </td>
                            <td class="min-w-56">
                                <select v-model="l.centro_costo_id" class="campo h-10" :disabled="!editable" :aria-label="`Centro línea ${i + 1}`">
                                    <option :value="null">{{ cuenta(l.cuenta_id)?.exige_centro_costo ? 'Elige un centro (obligatorio)' : 'Sin centro' }}</option>
                                    <option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option>
                                </select>
                                <p v-if="form.errors[`lineas.${i}.centro_costo_id` as keyof typeof form.errors]" class="mt-1 text-[13px] text-estado-error">{{ form.errors[`lineas.${i}.centro_costo_id` as keyof typeof form.errors] }}</p>
                            </td>
                            <td><input v-model="l.glosa" class="campo h-10" maxlength="200" :disabled="!editable" :aria-label="`Glosa línea ${i + 1}`" /></td>
                            <td class="w-40"><input v-model.number="l.monto" type="number" min="0" class="campo num h-10 text-right" :disabled="!editable" :aria-label="`Monto línea ${i + 1}`" /></td>
                            <td v-if="editable"><button v-if="form.lineas.length > 1" class="btn btn-secundario btn-sm" :aria-label="`Quitar línea ${i + 1}`" @click="quitar(i)">Quitar</button></td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr><td colspan="3" class="text-right font-semibold">Suma</td><td class="num text-right font-semibold">{{ pesos(suma) }}</td><td v-if="editable"></td></tr>
                        <tr v-if="diferencia !== 0"><td colspan="3" class="text-right text-estado-error">Falta repartir</td><td class="num text-right text-estado-error">{{ pesos(diferencia) }}</td><td v-if="editable"></td></tr>
                    </tfoot>
                </table>
            </div>
            <p v-if="form.errors.lineas" class="mt-2 text-[14px] text-estado-error">{{ form.errors.lineas }}</p>
            <p v-if="(form.errors as Record<string, string>).documento" class="mt-2 text-[14px] text-estado-error">{{ (form.errors as Record<string, string>).documento }}</p>
            <div v-if="editable" class="mt-4 flex flex-wrap gap-2">
                <button class="btn btn-secundario" @click="agregar"><Icono nombre="mas" :tamano="18" /> Agregar línea</button>
                <button v-if="form.lineas.length > 1" class="btn btn-secundario" @click="repartirIgual">Repartir en partes iguales</button>
                <button class="btn btn-primario ml-auto" :disabled="form.processing || diferencia !== 0" @click="guardar">{{ d.estado_imputacion === 'imputado' ? 'Guardar cambios' : 'Imputar' }}</button>
            </div>
            <p v-if="editable" class="mt-2 text-[13px] text-grafito">{{ numero(form.lineas.length) }} líneas. Sobre el monto del mantenedor de aprobaciones, otra persona debe aprobar antes de contabilizar.</p>
        </template>
    </section>

    <Modal :abierto="pidiendo !== null" :titulo="pidiendo === 'anular' ? 'Anular contabilización' : 'Rechazar reparto'" @cerrar="pidiendo = null">
        <Campo etiqueta="Motivo" id="motivo" obligatorio :ayuda="pidiendo === 'anular' ? 'Se registra un asiento de reverso y el documento vuelve a la bandeja.' : 'Quien imputó lo verá en la ficha.'">
            <textarea id="motivo" v-model="motivo" class="campo min-h-24" maxlength="300"></textarea>
        </Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="pidiendo = null">Cancelar</button>
            <button class="btn btn-primario" :disabled="!motivo.trim()" @click="accion(pidiendo!, { motivo })">{{ pidiendo === 'anular' ? 'Anular' : 'Rechazar' }}</button>
        </template>
    </Modal>
</template>
