<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class ShowSpendingRequest extends FormRequest
{
    /**
     * So o periodo e validado aqui. Mes, categorias, busca e ordenacao caem
     * no default em silencio porque vem da barra de enderecos; o periodo e
     * digitado pelo usuario num formulario, e um erro de validacao e a
     * resposta certa, nao uma tela de outro periodo. Mesma regra do export.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'de' => ['nullable', 'required_with:ate', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'required_with:de', 'date_format:Y-m-d', 'after_or_equal:de'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'de.required_with' => 'Informe a data inicial do período.',
            'ate.required_with' => 'Informe a data final do período.',
            'de.date_format' => 'Data inicial inválida.',
            'ate.date_format' => 'Data final inválida.',
            'ate.after_or_equal' => 'A data final precisa ser igual ou posterior à inicial.',
        ];
    }

    /**
     * Volta para a tela sem o periodo, preservando os demais filtros. O
     * redirect padrao (url anterior) entraria em laco quando o proprio
     * endereco com periodo invalido for a url anterior, como num recarregar.
     */
    protected function getRedirectUrl(): string
    {
        return route('spending.index', Arr::except($this->query->all(), ['de', 'ate']));
    }
}
