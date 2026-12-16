# Grundlagen der Statistik

Short introduction with inline maths $\bar{x} = \frac{1}{n}\sum_i x_i$ and a price of $5 and $10.

## Mittelwert

The mean of a sample:

$$\mu = \frac{1}{n} \sum_{i=1}^{n} x_i$$

![Histogram of the sample](img/histogram.png)

```python
import numpy as np
x = np.array([1, 2, 3])
print(x.mean())
```

### Gewichteter Mittelwert

See [the variance chapter](varianz.md#definition) and [the docs](https://numpy.org).

## Varianz

```{.python .input}
#@tab pytorch
import torch
print(torch.ones(2))
```

```{.python .input}
#@tab mxnet
from mxnet import np
```

**Term**: A definition used by the glossary.
