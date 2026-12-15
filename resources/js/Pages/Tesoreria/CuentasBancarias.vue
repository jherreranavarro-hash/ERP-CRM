<script setup lang="ts">
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Cuenta { id: number; banco: string; numero: string; nombre: string; tipo: string; cuenta_contable_id: number | null; activa: boolean; cuenta: string | null; saldo_libro: number }
const props = defineProps<{ cuentas: Cuenta[]; tipos: Record<string, string>; cuentasContables: { id: number; codigo: string; nombre: string; clave: string | null }[] }>();
const puede = usePermisos();

const editando = ref<Cuenta | null>(null);
const abierto = ref(false);
const banco = props.cuentasContables.find((c) => c.clave === 'banco')?.id ?? null;
const form = useForm({ banco: '', numero: '', nombre: '', tipo: 'corriente', cuenta_contable_id: banco as number | null, activa: true });
function abrir(c: Cuenta | null) {
    editando.value = c;
    form.clearErrors();
    if (c) Object.assign(form, { banco: c.banco, numero: c.numero, nombre: c.nombre, tipo: c.tipo ?? 'corriente', cuenta_contable_id: c.cuenta_contable_id, activa: c.activa });
    else form.reset();
    abierto.value = true;
}
const guardar = () => {
    const op = { preserveScroll: true, onSuccess: () => (abierto.value = false) };
    editando.value ? form.put(`/tesoreria/cuentas-bancarias/${editando.value.id}`, op) : form.post('/tesoreria/cuentas-bancarias', op);
};
</script>

<template>
    <Head title="Cuentas bancarias" />
    <Encabezado titulo="Cuentas bancarias" bajada="Cada cuenta de la empresa activa, ligada a su cuenta contable. Las nóminas de pago y la conciliación salen de aquí.">
        <button v-if="puede('tesoreria.cuentas-bancarias.crear')" class="btn btn-primario" @click="abrir(null)"><Icono nombre="mas" :tamano="18" /> Nueva cuenta</button>
    </Encabezado>

    <div class="tarjeta overflow-x-auto">
        <table v-if="cuentas.length" class="tabla">
            <thead><tr><th>Banco</th><th>N° de cuenta</th><th>Nombre</th><th>Tipo</th><th>Cuenta contable</th><th class="text-right">Saldo en libros</th><th>Estado</th><th class="w-px"></th></tr></thead>
            <tbody>
                <tr v-for="c in cuentas" :key="c.id">
                    <td class="font-semibold">{{ c.banco }}</td>
                    <td class="num">{{ c.numero }}</td>
                    <td>{{ c.nombre }}</td>
                    <td>{{ tipos[c.tipo] ?? c.tipo }}</td>
                    <td class="text-[14px] text-grafito">{{ c.cuenta }}</td>
                    <td class="num text-right">{{ pesos(c.saldo_libro) }}</td>
                    <td><Chip chico :tono="c.activa ? 'ok' : 'neutro'">{{ c.activa ? 'Activa' : 'Inactiva' }}</Chip></td>
                    <td><button v-if="puede('tesoreria.cuentas-bancarias.editar')" class="btn btn-secundario btn-sm" @click="abrir(c)">Editar</button></td>
                </tr>
            </tbody>
        </table>
        <Vacio v-else titulo="Sin cuentas bancarias" texto="Agrega la cuenta corriente desde donde pagas a proveedores." />
    </div>

    <Modal :abierto="abierto" :titulo="editando ? 'Editar cuenta bancaria' : 'Nueva cuenta bancaria'" @cerrar="abierto = false">
        <form id="form-cuenta" class="grid gap-5 sm:grid-cols-2" @submit.prevent="guardar">
            <Campo etiqueta="Banco" id="banco" :error="form.errors.banco" obligatorio><input id="banco" v-model="form.banco" class="campo h-11" maxlength="60" /></Campo>
            <Campo etiqueta="N° de cuenta" id="numero" :error="form.errors.numero" obligatorio><input id="numero" v-model="form.numero" class="campo num h-11" maxlength="30" /></Campo>
            <Campo etiqueta="Nombre" id="nombre" :error="form.errors.nombre" obligatorio ayuda="Para reconocerla, p. ej. «Pago proveedores»."><input id="nombre" v-model="form.nombre" class="campo h-11" maxlength="100" /></Campo>
            <Campo etiqueta="Tipo" id="tipo" :error="form.errors.tipo" obligatorio>
                <select id="tipo" v-model="form.tipo" class="campo h-11"><option v-for="(n, k) in tipos" :key="k" :value="k">{{ n }}</option></select>
            </Campo>
            <Campo etiqueta="Cuenta contable" id="cuenta-contable" :error="form.errors.cuenta_contable_id" obligatorio class="sm:col-span-2">
                <select id="cuenta-contable" v-model="form.cuenta_contable_id" class="campo h-11"><option :value="null">Elige</option><option v-for="c in cuentasContables" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <label class="flex items-center gap-2 text-[15px]"><input v-model="form.activa" type="checkbox" class="h-5 w-5" /> Activa</label>
        </form>
        <template #pie>
            <button class="btn btn-secundario" @click="abierto = false">Cancelar</button>
            <button type="submit" form="form-cuenta" class="btn btn-primario" :disabled="form.processing">Guardar</button>
        </template>
    </Modal>
</template>
